<?php

namespace App\Http\Controllers;

use App\Models\DeviceBinding;
use App\Services\DeviceBindingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class DeviceBindingController extends Controller
{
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
        $oldBinding = DeviceBinding::where('user_id', $user->id)->first();
        $user->setRelation('deviceBinding', $oldBinding);

        if ($oldBinding) {
            $request->validate(['password' => 'required|string']);
            if (!Hash::check($request->input('password'), $user->password)) {
                if ($request->expectsJson() || $request->ajax()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Incorrect password confirmation for device binding.',
                    ], 422);
                }
                return back()->with('error', 'Incorrect password confirmation for device binding.');
            }
        }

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
        $request->validate(['password' => 'required|string']);
        if (!Hash::check($request->input('password'), $user->password)) {
            return $request->expectsJson() || $request->ajax()
                ? response()->json(['success' => false, 'message' => 'Incorrect password.'], 422)
                : back()->with('error', 'Incorrect password.');
        }

        $binding = DeviceBinding::where('user_id', $user->id)->first();
        $user->setRelation('deviceBinding', $binding);
        if ($binding && $binding->isLocked()) {
            $lockedMsg = $binding->isAdminLocked()
                ? 'This device is locked by an administrator and cannot be unbound. Please contact your school administrator.'
                : 'Unlock the device before unbinding it.';
            return $request->expectsJson() || $request->ajax()
                ? response()->json(['success' => false, 'message' => $lockedMsg], 423)
                : back()->with('error', $lockedMsg);
        }

        $previousDeviceName = $binding?->device_name ?: 'Registered Device';
        $previousChangeCount = (int) ($binding?->change_count ?? 0);
        $wasBound = $binding !== null;

        $service->resetBinding($user);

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
        $binding = DeviceBinding::where('user_id', $user->id)->first();
        $user->setRelation('deviceBinding', $binding);
        if ($binding && $binding->isAdminLocked() && !$user->isAdmin()) {
            $msg = 'This device is already locked by an administrator.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 403);
            }
            return back()->with('error', $msg);
        }

        $reason = mb_substr(trim((string) $request->input('reason', 'Student anti-theft freeze')), 0, 255);
        if ($reason === '') {
            $reason = 'Student anti-theft freeze';
        }
        $success = $service->lockBinding($user, $reason, $user->role);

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

        // Require password confirmation to unlock
        $request->validate(['password' => 'required|string']);
        if (!Hash::check($request->input('password'), $user->password)) {
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Incorrect password.',
                ], 422);
            }
            return back()->with('error', 'Incorrect password.');
        }

        $binding = DeviceBinding::where('user_id', $user->id)->first();
        $user->setRelation('deviceBinding', $binding);
        if (!$binding) {
            $msg = 'No bound device found to unlock.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 404);
            }
            return back()->with('error', $msg);
        }

        if ($binding->isAdminLocked() && !$user->isAdmin()) {
            $msg = 'This device was locked by an administrator and cannot be self-unlocked. Please contact your school administrator.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 403);
            }
            return back()->with('error', $msg);
        }

        $success = $service->unlockBinding($user);

        if (!$success) {
            $msg = 'No bound device found to unlock.';
            if ($request->expectsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 404);
            }
            return back()->with('error', $msg);
        }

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
