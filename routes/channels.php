<?php

use App\Http\Middleware\AdminTwoFactor;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Broadcast Channels
|--------------------------------------------------------------------------
*/

// Private channel — only the authenticated user themselves can listen (admins require 2FA)
Broadcast::channel('notifications.{userId}', function ($user, $userId) {
    if ((int) $user->id !== (int) $userId) {
        return false;
    }

    return !$user->isAdmin() || AdminTwoFactor::isVerifiedFor(request(), $user);
});

// Private channel — only the teacher themselves can listen
Broadcast::channel('teacher.{teacherId}', function ($user, $teacherId) {
    return (int) $user->id === (int) $teacherId && $user->isTeacher();
});

// Private channel — admin dashboard (only 2FA-verified authenticated admins can listen)
Broadcast::channel('admin-dashboard', function ($user) {
    return $user && $user->isAdmin() && AdminTwoFactor::isVerifiedFor(request(), $user);
});

// Private channel — only the teacher themselves (or 2FA-verified admin) can listen on their dashboard
Broadcast::channel('teacher-dashboard.{teacherId}', function ($user, $teacherId) {
    return (int) $user->id === (int) $teacherId
        && ($user->isTeacher() || ($user->isAdmin() && AdminTwoFactor::isVerifiedFor(request(), $user)));
});

Broadcast::channel('assistant-session.{sessionId}', function ($user, $sessionId) {
    $session = \App\Models\AttendanceSession::find($sessionId);
    return $session && $user->can('viewAssistantQr', $session);
});
