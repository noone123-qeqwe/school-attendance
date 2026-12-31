<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    /**
     * The Request attribute / View share key used to propagate the nonce.
     * Blade templates read it via csp_nonce() or {{ request()->attributes->get('csp_nonce') }}.
     */
    public const NONCE_KEY = 'csp_nonce';

    /**
     * Handle an incoming request: generate a per-request CSP nonce, build a
     * restrictive Content-Security-Policy, and attach all HTTP security headers.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // ── 1. Generate a cryptographically secure per-request nonce ──────────
        $nonce = base64_encode(random_bytes(16));
        $request->attributes->set(self::NONCE_KEY, $nonce);

        // Share with all Blade views so {{ csp_nonce() }} / @cspNonce works
        View::share(self::NONCE_KEY, $nonce);

        $response = $next($request);

        // ── 2. Standard security headers ─────────────────────────────────────
        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-XSS-Protection', '1; mode=block');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'geolocation=(self), camera=(self), microphone=()');

        // ── 3. Restrictive Content-Security-Policy with per-request nonce ────
        //
        // unsafe-eval: REMOVED — no dynamic code evaluation permitted.
        // unsafe-inline scripts: replaced by 'nonce-…' so inline blocks pass only
        //   when they carry the matching nonce attribute.
        // connect-src: restricted to same-origin + the specific CDN / API hosts
        //   the app actually fetches at runtime; ws:/wss: for Reverb/Echo.
        // form-action: 'self' only — no third-party POST targets.
        //
        $assetOrigin = '';
        $assetUrl = (string) config('app.asset_url', '');
        $assetParts = $assetUrl !== '' ? parse_url($assetUrl) : false;
        if (filter_var($assetUrl, FILTER_VALIDATE_URL) && is_array($assetParts) && isset($assetParts['scheme'], $assetParts['host']) &&
            in_array(strtolower($assetParts['scheme']), ['http', 'https'], true)) {
            $assetOrigin = strtolower($assetParts['scheme']) . '://' . strtolower($assetParts['host']);
            if (isset($assetParts['port'])) {
                $assetOrigin .= ':' . $assetParts['port'];
            }

            $appParts = parse_url((string) config('app.url', ''));
            $appOrigin = is_array($appParts) && isset($appParts['scheme'], $appParts['host'])
                ? strtolower($appParts['scheme']) . '://' . strtolower($appParts['host']) . (isset($appParts['port']) ? ':' . $appParts['port'] : '')
                : '';
            if ($assetOrigin === $appOrigin) {
                $assetOrigin = '';
            }
        }
        $assetSource = $assetOrigin !== '' ? ' ' . $assetOrigin : '';

        $faceGuidanceWasm = $request->routeIs('login', 'qr.scan', 'settings.biometrics.face', 'peer-snap.index', 'device.auth.show') ? " 'wasm-unsafe-eval'" : '';
        $turnstileEnabled = trim((string) config('security.turnstile_site_key', '')) !== ''
            && trim((string) config('security.turnstile_secret_key', '')) !== '';
        $turnstileScriptSource = $turnstileEnabled ? ' https://challenges.cloudflare.com' : '';
        $turnstileFrameDirective = $turnstileEnabled ? "frame-src 'self' https://challenges.cloudflare.com;" : '';

        $csp = implode(' ', array_filter([
            "default-src 'self';",

            // Script blocks require this request's nonce. Legacy inline event attributes remain enabled separately below.
            "script-src 'self' 'nonce-{$nonce}' https://cdn.jsdelivr.net{$assetSource}{$faceGuidanceWasm}{$turnstileScriptSource};",
            "script-src-attr 'unsafe-inline';",

            // Styles: nonce for inline styles; CDN origins for Bootstrap / Fonts.
            // 'unsafe-inline' kept here because moving every inline style to a
            // nonce attribute requires templating changes across all views — this
            // is the pragmatic intermediate step. Remove once all inline styles
            // are extracted to .css files or given nonce attributes.
            "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net https://fonts.googleapis.com{$assetSource};",

            "font-src 'self' data: https://fonts.gstatic.com https://cdn.jsdelivr.net{$assetSource};",

            // Images: data: / blob: for canvas/QR; specific remote hosts only.
            "img-src 'self' data: blob: https://ui-avatars.com https://api.qrserver.com https://*.tile.openstreetmap.org https://server.arcgisonline.com https://res.cloudinary.com https://*.cloudinary.com{$assetSource};",

            // Fetch / XHR: same-origin + WebSocket for real-time + Cloudinary + connectivity probe hosts
            "connect-src 'self' wss: https://res.cloudinary.com https://*.cloudinary.com https://www.google.com https://1.1.1.1 https://cloudflare.com{$assetSource};",

            "media-src 'self' data: blob: https://res.cloudinary.com https://*.cloudinary.com{$assetSource};",

            // Workers / frames / base / objects
            "worker-src 'self' blob:;",
            $turnstileFrameDirective,
            "frame-ancestors 'self';",
            "base-uri 'self';",
            "object-src 'none';",

            // Only allow form POSTs to our own origin — blocks phishing redirects.
            "form-action 'self';",

            // Upgrade insecure requests in production to avoid mixed-content.
            app()->isProduction() ? "upgrade-insecure-requests;" : '',
        ]));

        if (!$response->headers->has('Content-Security-Policy')) {
            $response->headers->set('Content-Security-Policy', trim($csp));
        }

        // ── 4. HSTS ──────────────────────────────────────────────────────────
        // Set unconditionally in production so it survives behind a TLS-terminating
        // proxy that forwards plain HTTP to the app — isSecure() would be false
        // there without proper proxy trust, so we key off APP_ENV instead.
        if (app()->isProduction()) {
            $response->headers->set(
                'Strict-Transport-Security',
                'max-age=31536000; includeSubDomains; preload'
            );
        } elseif ($request->isSecure()) {
            // Dev / staging: only set if the connection is genuinely TLS
            $response->headers->set('Strict-Transport-Security', 'max-age=0');
        }

        // ── 5. Attach deployed git commit header for automated deployment verification ──
        try {
            $commit = app(\App\Services\VersionService::class)->getCommit();
            if (!empty($commit) && $commit !== 'prod') {
                $response->headers->set('X-App-Commit', $commit);
            }
        } catch (\Throwable $e) {}

        // ── 6. Remove server-fingerprinting headers ───────────────────────────
        $response->headers->remove('X-Powered-By');
        $response->headers->remove('Server');

        return $response;
    }
}
