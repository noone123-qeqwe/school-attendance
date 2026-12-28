<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class AccountLockoutService
{
    public const MAX_ATTEMPTS = 5;
    public const LOCKOUT_SECONDS = 900; // 15 minutes
    public const IP_MAX_ATTEMPTS = 50; // Higher threshold for shared networks/Wi-Fi

    /**
     * Check if an IP address is a private, local, or loopback network address.
     */
    public function isPrivateOrLoopbackIp(?string $ip): bool
    {
        $clean = trim((string) $ip);
        if ($clean === '') {
            return false;
        }

        if (strtolower($clean) === 'localhost') {
            return true;
        }

        $packedIp = @inet_pton($clean);
        if ($packedIp === false) {
            // Invalid or missing client IPs must not get the private-network exemption.
            return false;
        }

        // Treat IPv4-mapped IPv6 values the same as their native IPv4 address.
        if (strlen($packedIp) === 16 && substr($packedIp, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $packedIp = substr($packedIp, 12);
        }

        $ranges = strlen($packedIp) === 4
            ? [
                ['10.0.0.0', 8],
                ['172.16.0.0', 12],
                ['192.168.0.0', 16],
                ['127.0.0.0', 8],
                ['169.254.0.0', 16],
                ['0.0.0.0', 8],
            ]
            : [
                ['::1', 128],
                ['::', 128],
                ['fc00::', 7],
                ['fe80::', 10],
            ];

        foreach ($ranges as [$network, $prefix]) {
            $packedNetwork = inet_pton($network);
            if ($packedNetwork !== false && $this->ipMatchesNetwork($packedIp, $packedNetwork, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Normalize the account identifier (email, student_number, employee_id).
     */
    private function normalizeIdentifier(?string $identifier): string
    {
        return strtolower(trim((string) $identifier));
    }

    /**
     * Canonical lockout identifier bound to a resolved User primary key so
     * varying email / student_number / employee_id / phone aliases cannot bypass lockout.
     */
    public function canonicalIdentifierForUser(\App\Models\User $user): string
    {
        return 'uid:' . $user->id;
    }

    /**
     * Check if a resolved user account is locked out under its canonical ID or known identifiers.
     */
    public function isUserLocked(\App\Models\User $user): bool
    {
        if ($this->isAccountLocked($this->canonicalIdentifierForUser($user))) {
            return true;
        }

        foreach (array_filter([$user->email, $user->student_number, $user->employee_id, $user->phone]) as $alias) {
            if ($this->isAccountLocked((string) $alias)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Record a failed attempt against both the raw identifier and canonical user ID (when resolved).
     */
    public function recordFailedAttemptForUser(?\App\Models\User $user, ?string $identifier, ?string $ip): array
    {
        $result = $this->recordFailedAttempt($identifier, $ip);

        if ($user) {
            $canonicalKey = $this->accountKey($this->canonicalIdentifierForUser($user));
            if ($canonicalKey) {
                $canonicalAttempts = $this->incrementCounter($canonicalKey, self::MAX_ATTEMPTS);
                $canonicalLocked = $canonicalAttempts >= self::MAX_ATTEMPTS;
                $result['locked'] = $result['locked'] || $canonicalLocked;
                $result['attempts'] = max((int) $result['attempts'], $canonicalAttempts);
                $result['remaining_attempts'] = min((int) $result['remaining_attempts'], max(0, self::MAX_ATTEMPTS - $canonicalAttempts));
            }
        }

        return $result;
    }

    /**
     * Clear account-scoped lockout counters for a user (never clears shared IP brute-force counters).
     */
    public function clearForUser(\App\Models\User $user, ?string $submittedIdentifier = null): void
    {
        $identifiers = array_filter([
            $this->canonicalIdentifierForUser($user),
            $submittedIdentifier,
            $user->email,
            $user->student_number,
            $user->employee_id,
            $user->phone,
        ]);

        foreach (array_unique($identifiers) as $id) {
            $this->clear((string) $id, null);
        }
    }

    /**
     * Check if the specific account identifier is locked out.
     */
    public function isAccountLocked(?string $identifier): bool
    {
        $accKey = $this->accountKey($identifier);
        return $accKey && (int) Cache::get($accKey . ':attempts', 0) >= self::MAX_ATTEMPTS;
    }

    /**
     * Check if the account or IP is currently locked out.
     */
    public function isLocked(?string $identifier, ?string $ip): bool
    {
        if ($this->isAccountLocked($identifier)) {
            return true;
        }

        // Loopback and private campus subnets are immune to blanket IP lockouts
        if ($this->isPrivateOrLoopbackIp($ip)) {
            return false;
        }

        $ipKey = $this->ipKey($ip);
        if ($ipKey && (int) Cache::get($ipKey . ':attempts', 0) >= self::IP_MAX_ATTEMPTS) {
            return true;
        }

        return false;
    }

    /**
     * Get remaining lockout seconds for an account or IP (only for counters actually locked).
     */
    public function getRemainingSeconds(?string $identifier, ?string $ip): int
    {
        $accKey = $this->accountKey($identifier);
        $ipKey  = $this->ipKey($ip);

        $now = now()->timestamp;
        $accRemaining = 0;
        if ($accKey && (int) Cache::get($accKey . ':attempts', 0) >= self::MAX_ATTEMPTS) {
            $accExpiry = (int) Cache::get($accKey . ':expires_at', 0);
            $accRemaining = max(0, $accExpiry - $now);
        }

        $ipRemaining = 0;
        if ($ipKey && !$this->isPrivateOrLoopbackIp($ip) && (int) Cache::get($ipKey . ':attempts', 0) >= self::IP_MAX_ATTEMPTS) {
            $ipExpiry = (int) Cache::get($ipKey . ':expires_at', 0);
            $ipRemaining = max(0, $ipExpiry - $now);
        }

        return max($accRemaining, $ipRemaining, 0);
    }

    /**
     * Get remaining login attempts before lockout.
     */
    public function getRemainingAttempts(?string $identifier, ?string $ip): int
    {
        $accKey = $this->accountKey($identifier);
        $currentAcc = $accKey ? (int) Cache::get($accKey . ':attempts', 0) : 0;
        
        return max(0, self::MAX_ATTEMPTS - $currentAcc);
    }

    /**
     * Record a failed login attempt with progressive delay.
     */
    public function recordFailedAttempt(?string $identifier, ?string $ip): array
    {
        $accKey = $this->accountKey($identifier);
        $ipKey  = $this->ipKey($ip);

        $accAttempts = 0;
        if ($accKey) {
            $accAttempts = $this->incrementCounter($accKey, self::MAX_ATTEMPTS);
        }

        $ipAttempts = 0;
        if ($ipKey) {
            $ipAttempts = $this->incrementCounter($ipKey, self::IP_MAX_ATTEMPTS);
        }

        $ipLocked = $ipAttempts >= self::IP_MAX_ATTEMPTS && !$this->isPrivateOrLoopbackIp($ip);
        $isLocked = ($accAttempts >= self::MAX_ATTEMPTS) || $ipLocked;

        if ($isLocked) {
            Log::warning('Account/IP locked out due to excessive failed attempts', [
                'acc_attempts' => $accAttempts,
                'ip_attempts' => $ipAttempts,
            ]);

            try {
                app(SecurityAlertService::class)->alert(
                    event: $ipLocked ? 'ip_brute_force_lockout' : 'account_lockout_triggered',
                    title: $ipLocked ? 'IP Brute-Force Lockout Triggered' : 'Account Lockout Triggered',
                    message: $ipLocked
                        ? "An IP reached {$ipAttempts} failed login attempts and was temporarily locked out for " . self::LOCKOUT_SECONDS . 's.'
                        : "An account reached {$accAttempts} failed login attempts and was temporarily locked out for " . self::LOCKOUT_SECONDS . 's.',
                    context: [
                        'acc_attempts' => $accAttempts,
                        'ip_attempts' => $ipAttempts,
                        'ip_locked' => $ipLocked,
                        'lockout_seconds' => self::LOCKOUT_SECONDS,
                    ],
                    notifyAdmins: true,
                    dedupScope: $accKey ?? $ipKey ?? 'lockout'
                );
            } catch (\Throwable) {
                // Alert dispatch must never disrupt authentication throttling.
            }
        } else {
            // Progressive delay on repeated failures (after 2 failed attempts)
            $effectiveAttempts = max($accAttempts, $ipAttempts);
            if ($effectiveAttempts >= 3 && !app()->environment('testing')) {
                $delayMicroseconds = min(1000000, ($effectiveAttempts - 2) * 300000);
                usleep($delayMicroseconds);
            }
        }

        return [
            'locked' => $isLocked,
            'attempts' => $accAttempts,
            'remaining_attempts' => max(0, self::MAX_ATTEMPTS - $accAttempts),
            'lockout_seconds' => self::LOCKOUT_SECONDS,
        ];
    }

    /**
     * Clear failed login attempts for an account after successful authentication.
     * Deliberately leaves IP-wide brute-force counters intact so logging into a
     * disposable attacker account cannot wipe an IP's failed-attempt counter.
     */
    public function clear(?string $identifier, ?string $ip): void
    {
        $accKey = $this->accountKey($identifier);

        if ($accKey) {
            Cache::forget($accKey . ':attempts');
            Cache::forget($accKey . ':expires_at');
        }
    }

    private function accountKey(?string $identifier): ?string
    {
        $clean = $this->normalizeIdentifier($identifier);
        if ($clean !== '' && $this->isTestAccount($clean)) {
            return null;
        }

        return $clean !== '' ? 'lockout:acc:' . $this->fingerprint($clean) : null;
    }

    /**
     * Accounts being tested are not locked, so nothing is counted for them. The per-minute
     * sign-in limit and the IP lock still apply. An end time that is missing, passed or more
     * than a day away turns this off, so a forgotten setting cannot leave an account open.
     */
    private function isTestAccount(string $identifier): bool
    {
        $listed = array_filter(array_map('trim', explode(',', (string) config('security.lockout_test_accounts'))));
        $until = trim((string) config('security.lockout_test_until'));
        if ($listed === [] || $until === '') {
            return false;
        }
        try {
            $end = Carbon::parse($until, config('app.timezone'));
        } catch (\Throwable) {
            return false;
        }
        if ($end->isPast() || $end->gt(now()->addDay())) {
            return false;
        }

        $id = str_starts_with($identifier, 'uid:')
            ? (int) substr($identifier, 4)
            : (int) User::findByIdentifier($identifier, false)?->id;

        return $id > 0 && collect($listed)->contains(fn (string $account) => User::findByIdentifier($account, false)?->id === $id);
    }

    private function ipKey(?string $ip): ?string
    {
        $clean = trim((string) $ip);
        return $clean !== '' ? 'lockout:ip:' . $this->fingerprint($clean) : null;
    }

    private function fingerprint(string $value): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            $key = 'attendance-lockout';
        }

        return hash_hmac('sha256', $value, $key);
    }

    /**
     * Increment a lockout window under a cache lock so concurrent failures are
     * counted instead of overwriting one another on file and database stores.
     */
    private function incrementCounter(string $key, int $lockThreshold): int
    {
        try {
            return Cache::lock($key . ':mutex', 10)->block(2, function () use ($key) {
                $attemptKey = $key . ':attempts';
                $attempts = (int) Cache::get($attemptKey, 0) + 1;
                $expiresAt = now()->addSeconds(self::LOCKOUT_SECONDS)->timestamp;

                Cache::put($attemptKey, $attempts, self::LOCKOUT_SECONDS);
                Cache::put($key . ':expires_at', $expiresAt, self::LOCKOUT_SECONDS);

                return $attempts;
            });
        } catch (LockTimeoutException) {
            // Under lock-store contention, fail closed rather than drop a failed
            // attempt and leave the account/IP unprotected.
            $attemptKey = $key . ':attempts';
            $attempts = max((int) Cache::get($attemptKey, 0) + 1, $lockThreshold);
            Cache::put($attemptKey, $attempts, self::LOCKOUT_SECONDS);
            Cache::put($key . ':expires_at', now()->addSeconds(self::LOCKOUT_SECONDS)->timestamp, self::LOCKOUT_SECONDS);

            Log::warning('Rate limit counter lock timed out; applying a temporary fail-closed lockout', [
                'counter' => hash('sha256', $key),
            ]);

            return $attempts;
        }
    }

    private function ipMatchesNetwork(string $ip, string $network, int $prefix): bool
    {
        $wholeBytes = intdiv($prefix, 8);
        $remainingBits = $prefix % 8;

        if ($wholeBytes > 0 && substr($ip, 0, $wholeBytes) !== substr($network, 0, $wholeBytes)) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xff << (8 - $remainingBits)) & 0xff;

        return (ord($ip[$wholeBytes]) & $mask) === (ord($network[$wholeBytes]) & $mask);
    }
}
