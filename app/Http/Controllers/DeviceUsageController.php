<?php

namespace App\Http\Controllers;

use App\Models\AuthorizedLoginDevice;
use App\Services\DeviceSecurityAuditService;
use App\Services\DeviceUsageService;
use App\Services\LoginDeviceProof;
use App\Support\SettingsNavigation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

class DeviceUsageController extends Controller
{
    public function show(Request $request)
    {
        return redirect()->route(SettingsNavigation::accountRoute($request->user()), ['manage_devices' => 1]);
    }

    public function challenge(Request $request, LoginDeviceProof $proof): JsonResponse
    {
        $purpose = match ($request->route()->getName()) {
            'device.usage.challenge' => 'authorize',
            'api.device.challenge' => 'api',
            default => $request->input('purpose') === 'resume' ? 'resume' : 'recognize',
        };
        return $this->response(['challenge' => $proof->challenge($request, $purpose)]);
    }

    public function recognize(Request $request, LoginDeviceProof $proof): JsonResponse
    {
        $ticket = $proof->recognize($request);
        return $this->response(['ticket' => $ticket, 'expires_in' => LoginDeviceProof::TICKET_SECONDS]);
    }

    public function resume(Request $request, LoginDeviceProof $proof, DeviceUsageService $usage): JsonResponse
    {
        $pem = $proof->verify($request, 'resume');
        $user = $pem ? $usage->resume($request, $pem) : null;
        if (!$user) {
            Cookie::queue(Cookie::forget(DeviceUsageService::PERSONAL_COOKIE));
            return $this->response(['resumed' => false]);
        }
        $url = $user->isAdmin() ? route('admin.2fa.form') : SettingsNavigation::dashboardUrl($user);
        return $this->response(['resumed' => true, 'redirect' => $url]);
    }

    public function devices(Request $request, DeviceSecurityAuditService $audit): JsonResponse
    {
        return $this->response([
            'current' => $request->session()->get('device_usage.device_id'),
            'devices' => AuthorizedLoginDevice::forAccount($request->user())
                ->latest('last_used_at')->get(['id', 'label', 'last_used_at', 'created_at']),
            'security_events' => $audit->recentForUser($request->user(), 12),
        ]);
    }

    public function securityActivity(Request $request, DeviceSecurityAuditService $audit): JsonResponse
    {
        return $this->response([
            'events' => $audit->recentForUser($request->user(), 20),
        ]);
    }

    public function authorizeBrowser(Request $request, LoginDeviceProof $proof, DeviceUsageService $usage): JsonResponse
    {
        $data = $request->validate([
            'password' => ['bail', 'required', 'string', 'max:1024', 'current_password:web'],
            'label' => ['required', 'string', 'max:64'],
        ]);
        $pem = $proof->verify($request, 'authorize');
        if (!$pem) {
            return $this->response(['message' => 'Could not verify this browser. Please try again.'], 422);
        }
        $device = AuthorizedLoginDevice::forAccount($request->user())->firstOrNew([
            'user_id' => $request->user()->id,
            'key_id' => hash('sha256', $pem),
        ]);
        $device->label = $data['label'];
        $device->public_key = $pem;
        $request->session()->regenerate(true);
        // Authorization enables the checkbox for future logins. It never opts in for the user.
        $usage->startPersonal($request, $device);
        app(DeviceSecurityAuditService::class)->record(
            $request->user(),
            'device_authorized',
            'success',
            'Authorized personal device "' . $device->label . '" under this account.',
            'personal_device',
            $device->label,
            $request
        );
        return $this->response(['mode' => 'personal', 'remember' => false]);
    }

    public function revoke(Request $request, string $device, DeviceUsageService $usage): JsonResponse
    {
        $request->validate(['password' => ['bail', 'required', 'string', 'max:1024', 'current_password:web']]);
        $revokedLabel = null;
        DB::transaction(function () use ($request, $device, &$revokedLabel) {
            $record = AuthorizedLoginDevice::forAccount($request->user())->lockForUpdate()->findOrFail($device);
            $revokedLabel = $record->label;
            if ($record->api_token_id) {
                PersonalAccessToken::whereKey($record->api_token_id)->where('tokenable_id', $record->user_id)->delete();
            }
            $record->delete();
        });
        app(DeviceSecurityAuditService::class)->record(
            $request->user(),
            'device_revoked',
            'revoked',
            'Revoked authorized device "' . ($revokedLabel ?: 'Device') . '" and invalidated its trusted sessions.',
            'personal_device',
            $revokedLabel,
            $request
        );
        $current = $request->session()->get('device_usage.device_id') === $device;
        if ($current) {
            $usage->logout($request);
        }
        return $this->response(['signed_out' => $current, 'message' => 'Device access revoked.']);
    }

    public function activity(Request $request, DeviceUsageService $usage)
    {
        $usage->touch($request);
        return response()->noContent()->header('Cache-Control', 'private, no-store');
    }

    public function status(Request $request, DeviceUsageService $usage): JsonResponse
    {
        return $this->response([
            'user_id' => $request->user()->getAuthIdentifier(),
            'mode' => $request->session()->get('device_usage.mode', 'temporary'),
            'remember' => (bool) $request->session()->get('device_usage.remember', false),
            'remaining_seconds' => $usage->remainingSeconds($request),
        ]);
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return response()->json($data, $status)->header('Cache-Control', 'private, no-store');
    }
}
