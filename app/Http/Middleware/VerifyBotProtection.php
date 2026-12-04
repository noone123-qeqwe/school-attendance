<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class VerifyBotProtection
{
    /**
     * Hidden honeypot field names. Automated bots that blindly populate form
     * fields trip these, while real users leave them empty.
     *
     * @var array<int, string>
     */
    public const HONEYPOT_FIELDS = ['website_hp', 'company_website'];

    public const TURNSTILE_VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    /**
     * Enforce bot protection on public auth/registration POST endpoints.
     *
     * @param  string  $mode  'full' (honeypot + Turnstile when configured) or 'honeypot'
     */
    public function handle(Request $request, Closure $next, string $mode = 'full'): Response
    {
        if ((bool) config('security.honeypot_enabled', true)) {
            foreach (self::HONEYPOT_FIELDS as $field) {
                $value = $request->input($field);
                $filled = (is_string($value) && trim($value) !== '')
                    || (is_array($value) && count(array_filter($value, static fn ($v): bool => is_scalar($v) && trim((string) $v) !== '')) > 0);

                if ($filled) {
                    Log::warning('Bot honeypot triggered on public auth endpoint', [
                        'route' => $request->route()?->getName(),
                        'path' => $request->path(),
                        'ip' => $request->ip(),
                        'field' => $field,
                    ]);

                    return $this->reject($request, 'Unable to verify your request. Please refresh the page and try again.');
                }
            }
        }

        if ($mode !== 'honeypot' && $this->isTurnstileConfigured()) {
            $token = trim((string) $request->input('cf-turnstile-response', ''));
            if ($token === '') {
                return $this->reject($request, 'Please complete the human verification check and try again.');
            }

            if (!$this->verifyTurnstileToken($token, (string) $request->ip())) {
                Log::warning('Cloudflare Turnstile verification failed', [
                    'route' => $request->route()?->getName(),
                    'path' => $request->path(),
                    'ip' => $request->ip(),
                ]);

                return $this->reject($request, 'Human verification failed. Please refresh the page and try again.');
            }
        }

        return $next($request);
    }

    public function isTurnstileConfigured(): bool
    {
        return trim((string) config('security.turnstile_site_key', '')) !== ''
            && trim((string) config('security.turnstile_secret_key', '')) !== '';
    }

    private function verifyTurnstileToken(string $token, string $clientIp): bool
    {
        $secret = trim((string) config('security.turnstile_secret_key', ''));
        if ($secret === '') {
            return false;
        }

        try {
            $payload = [
                'secret' => $secret,
                'response' => $token,
            ];
            if ($clientIp !== '') {
                $payload['remoteip'] = $clientIp;
            }

            $response = Http::asForm()
                ->withoutRedirecting()
                ->connectTimeout(3)
                ->timeout(5)
                ->post(self::TURNSTILE_VERIFY_URL, $payload);

            if (!$response->successful()) {
                return false;
            }

            return (bool) $response->json('success', false);
        } catch (\Throwable $e) {
            Log::warning('Cloudflare Turnstile verification request failed (fail-closed)', [
                'exception' => get_class($e),
            ]);

            return false;
        }
    }

    private function reject(Request $request, string $message): Response
    {
        if ($request->expectsJson() || $request->ajax() || $request->is('api/*')) {
            return response()->json([
                'success' => false,
                'message' => $message,
                'errors' => [
                    'bot_verification' => [$message],
                ],
            ], 422);
        }

        return back()
            ->withInput($request->except(array_merge(
                ['_token', 'password', 'password_confirmation', 'cf-turnstile-response'],
                self::HONEYPOT_FIELDS
            )))
            ->withErrors(['bot_verification' => $message])
            ->with('error', $message);
    }
}
