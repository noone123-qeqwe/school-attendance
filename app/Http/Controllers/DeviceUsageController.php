<?php

namespace App\Http\Controllers;

use App\Services\DeviceUsageService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Hash;

class DeviceUsageController extends Controller
{
    public function show(Request $request)
    {
        $request->session()->put('device_usage.prompt', true);
        return redirect()->route('home');
    }

    public function choose(Request $request, DeviceUsageService $usage)
    {
        $data = $request->validate([
            'mode' => ['required', 'in:temporary,personal'],
            'remember' => ['sometimes', 'boolean'],
            'password' => ['nullable', 'string', 'max:1024'],
        ]);
        $user = $request->user();
        if ($data['mode'] === 'personal') {
            if (!$usage->recentlyAuthenticated($request)
                && (!is_string($data['password'] ?? null) || !Hash::check($data['password'], $user->password))) {
                return back()->withErrors(['password' => 'Confirm your account password to use a personal device.'], 'deviceUsage')
                    ->with('device_usage_retry', true);
            }
            $remember = $request->boolean('remember');
            // The persistent cookie is issued only after this explicit choice.
            if ($remember) {
                Auth::guard('web')->setRememberDuration(max(1, (int) config('device_usage.remember_days')) * 1440);
                Auth::guard('web')->login($user, true);
                Cookie::queue(DeviceUsageService::PERSONAL_COOKIE, (string) $user->getAuthIdentifier(), max(1, (int) config('device_usage.remember_days')) * 1440, null, null, config('session.secure'), true, false, 'lax');
            } else {
                $this->endRememberedLogin($request);
                Auth::guard('web')->login($user, false);
                Cookie::queue(Cookie::forget(DeviceUsageService::PERSONAL_COOKIE));
            }
            $request->session()->regenerate();
            $request->session()->put('device_usage', [
                'mode' => 'personal', 'authenticated_at' => now()->timestamp,
                'last_activity' => now()->timestamp, 'prompt' => false, 'remember' => $remember,
            ]);
        } else {
            $this->endRememberedLogin($request);
            Auth::guard('web')->login($user, false);
            $request->session()->regenerate();
            $usage->startTemporary($request);
            $request->session()->put('device_usage.prompt', false);
        }
        return redirect()->back(303)->with('success', 'Device preference updated.');
    }

    public function activity(Request $request, DeviceUsageService $usage)
    {
        $usage->touch($request);
        return response()->noContent()->header('Cache-Control', 'private, no-store');
    }

    private function endRememberedLogin(Request $request): void
    {
        if ($request->session()->get('device_usage.remember')) {
            Auth::guard('web')->logout();
        } else {
            Auth::guard('web')->logoutCurrentDevice();
        }
    }

    public function status(Request $request, DeviceUsageService $usage)
    {
        return response()->json([
            'user_id' => $request->user()->getAuthIdentifier(),
            'mode' => $request->session()->get('device_usage.mode', 'temporary'),
            'remaining_seconds' => $usage->remainingSeconds($request),
        ])->header('Cache-Control', 'private, no-store');
    }
}
