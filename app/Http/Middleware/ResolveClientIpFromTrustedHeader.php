<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

class ResolveClientIpFromTrustedHeader
{
    public function handle(Request $request, Closure $next): Response
    {
        $header = trim((string) config('app.client_ip_header'));

        if ($header !== '') {
            $trustedProxiesRaw = trim((string) env('TRUSTED_PROXIES', ''));
            $remoteAddr = (string) $request->server->get('REMOTE_ADDR', '');
            $peerTrusted = $trustedProxiesRaw === '' || $trustedProxiesRaw === '*';

            if (!$peerTrusted && $remoteAddr !== '' && filter_var($remoteAddr, FILTER_VALIDATE_IP) !== false) {
                $proxyList = array_values(array_filter(array_map('trim', explode(',', $trustedProxiesRaw))));
                $peerTrusted = $proxyList !== [] && IpUtils::checkIp($remoteAddr, $proxyList);
            }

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
