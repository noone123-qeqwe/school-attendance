<?php

namespace App\Services;

use App\Models\BiometricAuthenticationLog;
use App\Models\User;

class BiometricAuthenticationLogService
{
    public function record(
        ?User $user,
        ?string $credentialId,
        string $eventType,
        string $status,
        string $method,
        ?string $failureReason = null
    ): void {
        BiometricAuthenticationLog::query()->create([
            'user_id' => $user?->getKey(),
            'credential_id' => $credentialId !== null ? mb_substr(trim($credentialId), 0, 2048) : null,
            'event_type' => mb_substr($eventType, 0, 24),
            'authentication_status' => mb_substr($status, 0, 24),
            'authentication_method' => mb_substr($method, 0, 64),
            'timestamp' => now(),
            'failure_reason' => $failureReason !== null ? mb_substr($failureReason, 0, 120) : null,
        ]);
    }
}
