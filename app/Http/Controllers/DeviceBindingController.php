<?php

namespace App\Http\Controllers;

use App\Models\DeviceBinding;
use App\Models\User;
use App\Services\BiometricReauthGrantService;
use App\Services\DeviceBindingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DeviceBindingController extends Controller
{
    /**
     * Authorize a sensitive device-binding operation via either a scoped session
     * reauth grant (X-Biometric-Authorization) or an explicit password field.
     *
     * @return array{ok: bool, grant_token: ?string, response?: JsonResponse|RedirectResponse}
     */
    private function verifyStepUp(Request $request, User $user, string $routeName): array
    {
        $grants = app(BiometricReauthGrantService::class);
        $token = $request->header('X-Biometric-Authorization') ?: $request->input('_biometric_reauth_token');
        $grantCheck = null;
        if (is_string($token) && $token !== '') {
            $grantCheck = $grants->authorize($request, $user, $routeName, $token);
            if ($grantCheck['allowed']) {
                return ['ok' => true, 'grant_token' => $token];
            }
        }

        $password = $request->input('password');
        if (is_string($password) && $password !== '' && strlen($password) <= 1024) {
            if (!Hash::check($password, (string) $user->password)) {
                $message = 'The password you entered is incorrect. Please try again.';
                $resp = ($request->expectsJson() || $request->ajax())
                    ? response()->json(['success' => false, 'code' => 'REAUTHENTICATION_FAILED', 'message' => $message], 422)
                        ->header('Cache-Control', 'private, no-store, max-age=0')
                    : back()->with('error', $message);

                return ['ok' => false, 'grant_token' => null, 'response' => $resp];
            }

            return ['ok' => true, 'grant_token' => null];
        }

        if ($grantCheck !== null) {
            $code = $grantCheck['code'];
            $message = match ($code) {
                'REAUTHORIZATION_EXPIRED' => 'Your verification session has expired. Please verify your identity again.',
                'REAUTHORIZATION_REVOKED' => 'Your verification session has ended. Please verify your identity again.',
                default => 'Confirm your account password to continue.',
            };
            $status = $code === 'REAUTHENTICATION_REQUIRED' ? 422 : 403;
            $resp = ($request->expectsJson() || $request->ajax())
                ? response()->json(['success' => false, 'code' => $code, 'message' => $message], $status)
                    ->header('Cache-Control', 'private, no-store, max-age=0')
                : back()->with('error', $message);

            return ['ok' => false, 'grant_token' => null, 'response' => $resp];
        }

        $request->validate(['password' => 'required|string|max:1024']);

        return ['ok' => false, 'grant_token' => null];
    }

    private function revokeStepUp(Request $request, User $user, string $scope, ?string $token): void
    {
        if (is_string($token) && $token !== '') {
            app(BiometricReauthGrantService::class)->revoke($request, $user, $scope, $token);
        }
    }
    /**
     * Get the device binding status for the authenticated user and current device.
     */
    public function status(Request $request, DeviceBindingService $service): JsonResponse
    {
        $user = $request->user();
        $binding = DeviceBinding::where('user_id', $user->id)->first();
        $user->setRelation('deviceBinding', $binding);
        $isBound = !is_null($binding);
        $isCurrent = $isBound && $service->isCurrentDevice($user, $request);

        return response()->json([
            'success'           => true,
            'is_bound'          => $isBound,
            'is_current_device' => $isCurrent,
            'binding'           => $binding ? [
                'id'                  => $binding->id,
                'device_name'         => $binding->device_name ?: 'Registered Device',
                'ip_address'          => $binding->ip_address ?: 'Unknown IP',
                'last_seen_at'        => $binding->last_seen_at?->toIso8601String(),
                'last_seen_human'     => $binding->last_seen_at ? $binding->last_seen_at->diffForHumans() : 'Recently',
                'last_verified_at'    => $binding->last_verified_at?->toIso8601String(),
                'last_verified_human' => $binding->last_verified_at ? $binding->last_verified_at->diffForHumans() : 'Recently',
                'device_icon'         => $binding->getDeviceIcon(),
                'is_locked'           => $binding->isLocked(),
                'locked_reason'       => $binding->locked_reason,
                'trust_score'         => (int) ($binding->trust_score ?? 85),
                'trust_level'         => $binding->getTrustLevel(),
                'gpu_info'            => $binding->getGpuInfo(),
                'display_info'        => $binding->getDisplayInfo(),
                'change_count'        => (int) $binding->change_count,
                'metadata'            => $binding->client_metadata,
            ] : null,
        ])->header('Cache-Control', 'private, no-store, max-age=0');
    }

    /**
     * Bind the current physical device to the authenticated user.
     */
    public function bind(Request $request, DeviceBindingService $service): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        if ($request->session()->get('device_usage.mode') !== 'personal') {
            $message = 'Authorize this browser in Settings before registering this device for attendance.';
            return $request->expectsJson() ? response()->json(['success' => false, 'message' => $message], 403) : back()->with('error', $message);
        }
        $stepUp = $this->verifyStepUp($request, $user, 'device.bind');
        if (!$stepUp['ok']) {
            return $stepUp['response'];
        }
        $oldBinding = DeviceBinding::where('user_id', $user->id)->first();
        $user->setRelation('deviceBinding', $oldBinding);

        if ($oldBinding?->isLocked()) {
            return $request->expectsJson() || $request->ajax()
                ? response()->json(['success' => false, 'message' => 'Unlock the device before rebinding.'], 423)
                : back()->with('error', 'Unlock the device before rebinding.');
        }

        $binding = $service->bind($user, $request, true);

        if (!$binding || !$service->isCurrentDevice($user, $request)) {
            $message = 'The device key could not be verified. Refresh the page and try again.';
            return $request->expectsJson() || $request->ajax()
                ? response()->json(['success' => false, 'message' => $message], 422)
                : back()->with('error', $message);
        }

        $this->revokeStepUp($request, $user, 'device.bind', $stepUp['grant_token']);

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success'           => true,
                'status'            => 'success',
                'message'           => 'This device has been successfully bound to your account for attendance.',
                'is_bound'          => true,
                'is_current_device' => true,
                'binding'           => [
                    'id'                  => $binding->id,
                    'device_name'         => $binding->device_name ?: 'Registered Device',
                    'ip_address'          => $binding->ip_address,
                    'last_seen_human'     => 'Just now',
                    'last_verified_human' => 'Just now',
                    'device_icon'         => $binding->getDeviceIcon(),
                    'is_locked'           => $binding->isLocked(),
                    'locked_reason'       => $binding->locked_reason,
                    'trust_score'         => (int) ($binding->trust_score ?? 85),
                    'trust_level'         => $binding->getTrustLevel(),
                    'gpu_info'            => $binding->getGpuInfo(),
                    'display_info'        => $binding->getDisplayInfo(),
                    'change_count'        => (int) $binding->change_count,
                    'metadata'            => $binding->client_metadata,
                ],
            ])->header('Cache-Control', 'private, no-store, max-age=0');
        }

        return back()->with('success', 'This device has been successfully bound to your account for attendance.');
    }

    /**
     * Unbind the device for the authenticated user.
     */
    public function unbind(Request $request, DeviceBindingService $service): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $stepUp = $this->verifyStepUp($request, $user, 'device.unbind');
        if (!$stepUp['ok']) {
            return $stepUp['response'];
        }

        $unbindResult = DB::transaction(function () use ($user, $service): array {
            $binding = DeviceBinding::where('user_id', $user->id)->lockForUpdate()->first();
            $user->setRelation('deviceBinding', $binding);
            if ($binding && $binding->isLocked()) {
                return ['status' => 'locked', 'binding' => $binding];
            }

            $previousDeviceName = $binding?->device_name ?: 'Registered Device';
            $previousChangeCount = (int) ($binding?->change_count ?? 0);
            $wasBound = $binding !== null;

            $service->resetBinding($user);

            return [
                'status' => 'ok',
                'was_bound' => $wasBound,
                'previous_device' => $previousDeviceName,
                'previous_change_count' => $previousChangeCount,
            ];
        });

        if ($unbindResult['status'] === 'locked') {
            $binding = $unbindResult['binding'];
            $lockedMsg = $binding->isAdminLocked()
                ? 'This device is locked by an administrator and cannot be unbound. Please contact your school administrator.'
                : 'Unlock the device before unbinding it.';
            return $request->expectsJson() || $request->ajax()
                ? response()->json(['success' => false, 'message' => $lockedMsg], 423)
                : back()->with('error', $lockedMsg);
        }

        $previousDeviceName = $unbindResult['previous_device'];
        $previousChangeCount = $unbindResult['previous_change_count'];
        $wasBound = $unbindResult['was_bound'];

        $this->revokeStepUp($request, $user, 'device.unbind', $stepUp['grant_token']);

        if ($wasBound) {
            activity('security')
                ->causedBy($user)
                ->withProperties([
                    'previous_device' => $previousDeviceName,
                    'previous_change_count' => $previousChangeCount,
                    'ip' => $request->ip(),
                ])
                ->log('User self-unbound attendance device');

            if ($user->isStudent()) {
                try {
                    app(\App\Services\SecurityAlertService::class)->alert(
                        event: 'student_device_unbound',
                        title: 'Student Unbound Attendance Device',
                        message: "Student {$user->name} ({$user->student_number}) self-unbound their registered device ({$previousDeviceName}) from IP {$request->ip()}.",
                        context: [
                            'user_id' => $user->id,
                            'previous_device' => $previousDeviceName,
                            'previous_change_count' => $previousChangeCount,
                            'ip' => $request->ip(),
                        ],
                        notifyAdmins: true,
                        dedupScope: 'device_unbind:' . $user->id
                    );
                } catch (\Throwable) {
                }
            }
        }

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success'           => true,
                'status'            => 'success',
                'message'           => 'Device successfully unbound. You may now bind this or another device.',
                'is_bound'          => false,
                'is_current_device' => false,
                'binding'           => null,
            ])->header('Cache-Control', 'private, no-store, max-age=0');
        }

        return back()->with('success', 'Device successfully unbound from your account.');
    }

    /**
     * Emergency lock the user's bound device (e.g., lost or stolen hardware).
     */
    public function lock(Request $request, DeviceBindingService $service): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $request->validate([
            'reason' => 'nullable|string|max:128',
        ]);

        $rawReason = $request->input('reason');
        $reason = is_string($rawReason) ? mb_substr(trim($rawReason), 0, 128) : '';
        if ($reason === '') {
            $reason = 'User anti-theft freeze';
        }
        // Self-lock records 'self' so teachers/parents are never locked out as admin-locked.
        $lockedByRole = $user->isStudent() ? 'student' : 'self';
        $lockOutcome = DB::transaction(function () use ($user, $service, $reason, $lockedByRole): string {
            $binding = DeviceBinding::where('user_id', $user->id)->lockForUpdate()->first();
            $user->setRelation('deviceBinding', $binding);
            if ($binding && $binding->isAdminLocked() && !$user->isAdmin()) {
                return 'admin_locked';
            }
            return $service->lockBinding($user, $reason, $lockedByRole) ? 'ok' : 'missing';
        });

        if ($lockOutcome === 'admin_locked') {
            $msg = 'This device is already locked by an administrator.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 403);
            }
            return back()->with('error', $msg);
        }

        $success = $lockOutcome === 'ok';

        if (!$success) {
            $msg = 'No bound device found to lock.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 404);
            }
            return back()->with('error', $msg);
        }

        $msg = 'Device has been locked successfully. Attendance clock-ins are frozen until unlocked.';
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success'   => true,
                'message'   => $msg,
                'is_locked' => true,
            ]);
        }
        return back()->with('success', $msg);
    }

    /**
     * Unlock the user's bound device with password confirmation.
     */
    public function unlock(Request $request, DeviceBindingService $service): JsonResponse|RedirectResponse
    {
        $user = $request->user();

        // Require password confirmation or scoped authorization grant to unlock
        $stepUp = $this->verifyStepUp($request, $user, 'device.unlock');
        if (!$stepUp['ok']) {
            return $stepUp['response'];
        }

        $outcome = DB::transaction(function () use ($user, $service): string {
            $binding = DeviceBinding::where('user_id', $user->id)->lockForUpdate()->first();
            $user->setRelation('deviceBinding', $binding);
            if (!$binding) {
                return 'missing';
            }

            if ($binding->isAdminLocked() && !$user->isAdmin()) {
                return 'admin_locked';
            }

            return $service->unlockBinding($user) ? 'unlocked' : 'missing';
        });

        if ($outcome === 'missing') {
            $msg = 'No bound device found to unlock.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 404);
            }
            return back()->with('error', $msg);
        }

        if ($outcome === 'admin_locked') {
            $msg = 'This device was locked by an administrator and cannot be self-unlocked. Please contact your school administrator.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 403);
            }
            return back()->with('error', $msg);
        }

        $this->revokeStepUp($request, $user, 'device.unlock', $stepUp['grant_token']);

        $msg = 'Device has been unlocked successfully. You can now record attendance.';
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json([
                'success'   => true,
                'message'   => $msg,
                'is_locked' => false,
            ]);
        }
        return back()->with('success', $msg);
    }
}
