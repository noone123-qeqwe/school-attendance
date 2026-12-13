<?php

use App\Http\Middleware\AdminTwoFactor;
use App\Http\Middleware\EnsureAdminIpWhitelisted;
use App\Services\FeatureFlagService;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
*/

// Private channel — only the authenticated active user themselves can listen (admins require 2FA + whitelisted IP)
Broadcast::channel('notifications.{userId}', function ($user, $userId) {
    if (!$user || !$user->isActive() || (int) $user->id !== (int) $userId) {
        return false;
    }

    if ($user->isAdmin()) {
        return AdminTwoFactor::isVerifiedFor(request(), $user)
            && EnsureAdminIpWhitelisted::allowsAdminRequest(request(), $user);
    }

    return true;
});

// Private channel — only the active teacher themselves can listen
Broadcast::channel('teacher.{teacherId}', function ($user, $teacherId) {
    return $user && $user->isActive() && (int) $user->id === (int) $teacherId && $user->isTeacher();
});

// Private channel — admin dashboard (only active, 2FA-verified, IP-whitelisted admins can listen)
Broadcast::channel('admin-dashboard', function ($user) {
    return $user
        && $user->isActive()
        && $user->isAdmin()
        && AdminTwoFactor::isVerifiedFor(request(), $user)
        && EnsureAdminIpWhitelisted::allowsAdminRequest(request(), $user);
});

// Private channel — only the active teacher themselves (or active, 2FA-verified, IP-whitelisted admin) can listen
Broadcast::channel('teacher-dashboard.{teacherId}', function ($user, $teacherId) {
    if (!$user || !$user->isActive()) {
        return false;
    }

    if ($user->isAdmin()) {
        return AdminTwoFactor::isVerifiedFor(request(), $user)
            && EnsureAdminIpWhitelisted::allowsAdminRequest(request(), $user);
    }

    return $user->isTeacher() && (int) $user->id === (int) $teacherId;
});

Broadcast::channel('assistant-session.{sessionId}', function ($user, $sessionId) {
    if (!$user || !$user->isActive() || !app(FeatureFlagService::class)->enabled('feature.student_assistant_qr')) {
        return false;
    }

    if (!ctype_digit((string) $sessionId)) {
        return false;
    }

    $session = \App\Models\AttendanceSession::find((int) $sessionId);
    return $session && $user->can('viewAssistantQr', $session);
});
