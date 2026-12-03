<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TeacherMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (!auth()->check()) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
            }
            return redirect()->route('login')->with('error', 'Please log in to access this area.');
        }

        $user = auth()->user();

        // Check if user has teacher role
        if (!$user->isTeacher()) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => 'Access denied. Instructor access required.'], 403);
            }
            if ($user->isAdmin()) {
                return redirect()->route('admin.dashboard')->with('error', 'Access denied. Instructor access required.');
            } elseif ($user->isParent()) {
                return redirect()->route('parent.dashboard')->with('error', 'Access denied. Instructor access required.');
            } elseif ($user->isStudent()) {
                return redirect()->route('home')->with('error', 'Access denied. Instructor access required.');
            }
            return redirect()->route('login')->with('error', 'Access denied. Teacher access required.');
        }

        // Set or refresh session role if missing or mismatched; Laravel persists the session at response end.
        if ($request->session()->get('user_role') !== $user->role) {
            $request->session()->put('user_role', $user->role);
        }

        return $next($request);
    }
}