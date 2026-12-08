<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

class ResolveClientIpFromTrustedHeader
{
    public static function isPeerTrusted(Request $request, ?string $peerRemoteAddr = null): bool
    {
        $trustedProxiesRaw = trim((string) config('app.trusted_proxies', ''));
        $remoteAddr = $peerRemoteAddr ?? (string) $request->attributes->get('original_remote_addr', $request->server->get('REMOTE_ADDR', ''));

        if ($trustedProxiesRaw === '*') {
            return true;
        }

        if ($trustedProxiesRaw === '') {
            // When TRUSTED_PROXIES is unset, only trust private/loopback edge proxy peers,
            // never direct public internet clients attempting to spoof CLIENT_IP_HEADER.
            return $remoteAddr !== ''
                && app(\App\Services\AccountLockoutService::class)->isPrivateOrLoopbackIp($remoteAddr);
        }

        if ($remoteAddr === '' || filter_var($remoteAddr, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        $proxyList = array_values(array_filter(array_map('trim', explode(',', $trustedProxiesRaw))));

        return $proxyList !== [] && IpUtils::checkIp($remoteAddr, $proxyList);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $header = trim((string) config('app.client_ip_header'));
        $originalRemoteAddr = (string) $request->server->get('REMOTE_ADDR', '');
        $request->attributes->set('original_remote_addr', $originalRemoteAddr);

        if ($header !== '') {
            $peerTrusted = self::isPeerTrusted($request, $originalRemoteAddr);
            $request->attributes->set('client_ip_peer_trusted', $peerTrusted);

            if ($peerTrusted) {
                $rawClientIp = $request->header($header);
                $clientIp = is_string($rawClientIp) ? trim($rawClientIp) : '';

                if ($clientIp !== '' && filter_var($clientIp, FILTER_VALIDATE_IP) !== false) {
                    // Override the proxy socket address before Laravel's throttle,
                    // audit, and authorization middleware read Request::ip().
                    $request->server->set('REMOTE_ADDR', $clientIp);

                    // Render terminates TLS at its edge. Accept only its HTTPS
                    // signal and never let a forwarded HTTP value downgrade URLs.
                    if (strtolower(trim((string) $request->header('X-Forwarded-Proto'))) === 'https') {
                        $request->server->set('HTTPS', 'on');
                    }
                }
            }
        }

        return $next($request);
    }
}
