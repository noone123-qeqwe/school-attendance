<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;
use App\Models\Setting;
use Illuminate\Support\Facades\Auth;

class EnsureAdminIpWhitelisted
{
    /**
     * Parse a comma-separated IP/CIDR whitelist string into trimmed non-empty entries.
     *
     * @return array<int, string>
     */
    public static function parseEntries(?string $whitelistString): array
    {
        if (!is_string($whitelistString) || trim($whitelistString) === '') {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $whitelistString)),
            static fn (string $entry): bool => $entry !== ''
        ));
    }

    /**
     * Validate a single IPv4, IPv6, or CIDR entry.
     */
    public static function isValidEntry(string $entry): bool
    {
        $entry = trim($entry);
        if ($entry === '') {
            return false;
        }

        if (!str_contains($entry, '/')) {
            return filter_var($entry, FILTER_VALIDATE_IP) !== false;
        }

        [$ip, $prefix] = explode('/', $entry, 2);
        if ($prefix === '' || !ctype_digit($prefix)) {
            return false;
        }

        $prefixInt = (int) $prefix;
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $prefixInt >= 0 && $prefixInt <= 32;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return $prefixInt >= 0 && $prefixInt <= 128;
        }

        return false;
    }

    /**
     * Resolve the administrator's client IP consistently with trusted header config.
     */
    public static function resolveClientIp(Request $request): ?string
    {
        $clientIpHeader = trim((string) config('app.client_ip_header'));
        $rawIp = $clientIpHeader !== ''
            ? $request->header($clientIpHeader)
            : $request->ip();

        if (!is_string($rawIp)) {
            return null;
        }

        $clientIp = trim($rawIp);

        return filter_var($clientIp, FILTER_VALIDATE_IP) !== false ? $clientIp : null;
    }

    /**
     * Check whether a client IP is permitted by a parsed whitelist array.
     *
     * @param  array<int, string>  $entries
     */
    public static function isIpAllowed(string $clientIp, array $entries): bool
    {
        if ($entries === []) {
            return true;
        }

        $validEntries = array_values(array_filter($entries, [self::class, 'isValidEntry']));
        if ($validEntries === []) {
            return false;
        }

        return IpUtils::checkIp($clientIp, $validEntries);
    }

    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Skip IP whitelist check in local development
        if (config('app.env') === 'local') {
            return $next($request);
        }

        $user = $request->user() ?? Auth::user();

        if ($user && $user->isAdmin()) {
            $entries = self::parseEntries(Setting::get('admin_ip_whitelist'));

            if ($entries !== []) {
                $clientIp = self::resolveClientIp($request);
                $wantsJson = $request->expectsJson() || $request->ajax() || $request->is('api/*');

                // A configured proxy header is trusted only when it contains a
                // single valid address. Fail closed rather than treating the
                // shared proxy address as an administrator's client address.
                if ($clientIp === null) {
                    if ($wantsJson) {
                        return response()->json(['success' => false, 'message' => 'Unable to verify client IP address.'], 403);
                    }
                    abort(403, 'Unable to verify client IP address.');
                }

                $isLoopbackInTesting = app()->environment('testing')
                    && in_array($clientIp, ['127.0.0.1', '::1'], true)
                    && trim((string) config('app.client_ip_header')) === '';

                if (!self::isIpAllowed($clientIp, $entries) && !$isLoopbackInTesting) {
                    if ($wantsJson) {
                        return response()->json(['success' => false, 'message' => 'Unauthorized IP address.'], 403);
                    }
                    abort(403, 'Unauthorized IP address.');
                }
            }
        }

        return $next($request);
    }
}
