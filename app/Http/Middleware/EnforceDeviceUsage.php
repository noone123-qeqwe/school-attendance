<?php

namespace App\Http\Middleware;

use App\Services\DeviceUsageService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

class EnforceDeviceUsage
{
    public function handle(Request $request, Closure $next): Response
    {
        $usage = app(DeviceUsageService::class);
        $guard = Auth::guard('web');
        $user = $guard->user();
        if ($user) {
            // A legacy remember cookie alone cannot opt a device into personal use.
            if ($guard->viaRemember()) {
                if (!hash_equals((string) $user->getAuthIdentifier(), (string) $request->cookie(DeviceUsageService::PERSONAL_COOKIE, ''))) {
                    return $this->endSession($request);
                }
                $usage->restorePersonal($request);
            } elseif (!$request->session()->has('device_usage.mode')) {
                $usage->startTemporary($request);
            }

            if ($usage->expired($request)) {
                return $this->endSession($request);
            }

            // Background polls must not keep an unattended session alive.
            if (!$request->ajax() && !$request->expectsJson() && !$request->is('device-usage/*')
                && ($request->header('Sec-Fetch-Mode') === null || $request->header('Sec-Fetch-Mode') === 'navigate')) {
                $usage->touch($request);
            }
        }

        $response = $next($request);
        if ($user || $guard->check()) {
            if (!$response->headers->hasCacheControlDirective('no-store') || !$response->headers->hasCacheControlDirective('private')) {
                $response->headers->set('Cache-Control', 'private, no-store');
            }
            $response->headers->set('Pragma', 'no-cache');
        }
        return $response;
    }

    private function endSession(Request $request): Response
    {
        $guard = Auth::guard('web');
        if ($guard->viaRemember() || $request->session()->get('device_usage.remember')) {
            $guard->logout();
        } else {
            $guard->logoutCurrentDevice();
        }
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Cookie::queue(Cookie::forget(DeviceUsageService::PERSONAL_COOKIE));
        $headers = ['Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0', 'Clear-Site-Data' => '"cache"'];
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => 'Your session expired. Please sign in again.', 'code' => 'SESSION_EXPIRED'], 401, $headers);
        }
        return redirect()->route('login')->withHeaders($headers)->with('error', 'Your session expired. Please sign in again.');
    }
}
