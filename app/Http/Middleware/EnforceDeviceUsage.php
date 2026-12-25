<?php

namespace App\Http\Middleware;

use App\Services\DeviceUsageService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnforceDeviceUsage
{
    public function handle(Request $request, Closure $next): Response
    {
        // Public version checks run without a session, so there is no signed-in session to enforce.
        if (!$request->hasSession()) {
            return $next($request);
        }

        $usage = app(DeviceUsageService::class);
        $guard = Auth::guard('web');
        $user = $guard->user();
        if ($user) {
            // Retire the old account-wide recaller. Resume now requires the browser key.
            if ($guard->viaRemember()) {
                return $this->endSession($request);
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
        $wasTemporary = $request->session()->get('device_usage.mode') === 'temporary';
        app(DeviceUsageService::class)->logout($request, 'expired');
        $message = $wasTemporary
            ? 'Temporary session expired. Please sign in again.'
            : 'Your session expired. Please sign in again.';
        $headers = ['Cache-Control' => 'private, no-store, no-cache, must-revalidate, max-age=0', 'Clear-Site-Data' => '"cache"'];
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['message' => $message, 'code' => 'SESSION_EXPIRED'], 401, $headers);
        }
        return redirect()->route('login')->withHeaders($headers)->with('error', $message);
    }
}
