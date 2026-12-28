<?php

namespace App\Http\Controllers;

use App\Models\AuthorizedLoginDevice;
use App\Services\PhoneNotifications\FirebaseSettings;
use App\Services\PhoneNotifications\PhoneNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PhoneNotificationController extends Controller
{
    /** Remember where to send this person's alerts. Only their own phone may register. */
    public function store(Request $request, PhoneNotificationService $phones, FirebaseSettings $settings): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'min:20', 'max:4096']]);
        $device = $phones->loginDeviceId($request);
        if (!$settings->ready() || !$device || !AuthorizedLoginDevice::forAccount($request->user())->whereKey($device)->exists()) {
            return response()->json(['success' => false, 'message' => 'Phone notifications are not available on this sign-in.'], 409);
        }

        $phones->register($request->user(), $device, $data['token']);
        $request->session()->put('phone_notifications_ready', now()->timestamp);

        return response()->json(['success' => true]);
    }

    /** Where a tapped notification lands. */
    public function open(Request $request): RedirectResponse
    {
        $user = $request->user();

        return redirect()->route(match (true) {
            $user->isAdmin() => 'admin.notifications',
            $user->isTeacher() => 'teacher.notifications',
            $user->isParent() => 'parent.notifications',
            default => 'notifications',
        });
    }
}
