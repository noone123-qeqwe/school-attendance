<?php

namespace App\Services;

use App\Models\DeviceSecurityEvent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class DeviceSecurityAuditService
{
    /**
     * Record a sanitized device-security audit event without ever storing passwords,
     * OTPs, recovery codes, session tokens, or biometric templates.
     */
    public function record(
        User $user,
        string $eventType,
        string $status,
        string $summary,
        ?string $method = null,
        ?string $deviceLabel = null,
        ?Request $request = null
    ): ?DeviceSecurityEvent {
        try {
            $req = $request ?? (app()->bound('request') ? request() : null);

            return DeviceSecurityEvent::create([
                'user_id' => $user->getKey(),
                'event_type' => Str::limit(trim($eventType), 64, ''),
                'status' => Str::limit(trim($status), 24, ''),
                'method' => $method !== null ? Str::limit(trim($method), 32, '') : null,
                'device_label' => $deviceLabel !== null ? Str::limit(trim($deviceLabel), 80, '') : null,
                'summary' => Str::limit(trim($summary), 255, ''),
                'ip_address' => $req?->ip() ? Str::limit((string) $req->ip(), 45, '') : null,
                'user_agent' => $req?->userAgent() ? Str::limit((string) $req->userAgent(), 255, '') : null,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('Unable to persist device security audit event.', [
                'event_type' => $eventType,
                'user_id' => $user->getKey(),
                'error_class' => $e::class,
            ]);

            return null;
        }
    }

    /** @return Collection<int, DeviceSecurityEvent> */
    public function recentForUser(User $user, int $limit = 15): Collection
    {
        return DeviceSecurityEvent::query()
            ->where('user_id', $user->getKey())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(max(1, min(50, $limit)))
            ->get(['id', 'event_type', 'status', 'method', 'device_label', 'summary', 'ip_address', 'created_at']);
    }
}
