<?php

namespace App\Services\PhoneNotifications;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class FirebaseSender
{
    public const SENT = 'sent';
    /** The app was removed from the phone, or signed out. */
    public const GONE = 'gone';
    public const RETRY = 'retry';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public function __construct(private FirebaseSettings $settings)
    {
    }

    /** @return self::SENT|self::GONE|self::RETRY */
    public function send(string $token, string $title, string $body, string $tag = 'attendance_alerts'): string
    {
        $account = $this->settings->serviceAccount();
        if (!$account) {
            return self::RETRY;
        }

        try {
            $response = Http::withToken($this->accessToken($account))->timeout(8)->connectTimeout(4)
                ->post("https://fcm.googleapis.com/v1/projects/{$account['project_id']}/messages:send", ['message' => [
                    'token' => $token,
                    'notification' => ['title' => $title, 'body' => $body],
                    'data' => ['attendance_alert' => '1'],
                    'android' => [
                        'priority' => 'HIGH',
                        'ttl' => '3600s',
                        'notification' => ['channel_id' => 'attendance_alerts', 'tag' => $tag, 'visibility' => 'PRIVATE'],
                    ],
                ]]);
        } catch (ConnectionException|RuntimeException $e) {
            Log::error('Phone notification could not be sent.', ['reason' => $e->getMessage()]);

            return self::RETRY;
        }

        if ($response->successful()) {
            return self::SENT;
        }
        $codes = collect((array) $response->json('error.details'))->pluck('errorCode');
        if ($codes->contains('UNREGISTERED') || $codes->contains('SENDER_ID_MISMATCH')) {
            return self::GONE;
        }
        if ($response->status() === 401) {
            Cache::forget($this->cacheKey($account));
        }
        Log::error('Firebase refused a phone notification.', ['status' => $response->status(), 'error' => $response->json('error.status')]);

        return self::RETRY;
    }

    /** @param array{project_id: string, client_email: string, private_key: string} $account */
    private function accessToken(array $account): string
    {
        if ($saved = Cache::get($this->cacheKey($account))) {
            return Crypt::decryptString($saved);
        }

        $encode = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $now = time();
        $unsigned = $encode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])).'.'.$encode((string) json_encode([
            'iss' => $account['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => self::TOKEN_URL,
            'iat' => $now,
            'exp' => $now + 3600,
        ]));
        $key = openssl_pkey_get_private(str_replace('\n', "\n", $account['private_key']));
        if (!$key || !openssl_sign($unsigned, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('The Firebase private key could not be read.');
        }

        $token = Http::asForm()->timeout(8)->connectTimeout(4)->post(self::TOKEN_URL, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $unsigned.'.'.$encode($signature),
        ])->json('access_token');
        if (!is_string($token) || $token === '') {
            throw new RuntimeException('Firebase did not accept the service account.');
        }
        Cache::put($this->cacheKey($account), Crypt::encryptString($token), now()->addMinutes(50));

        return $token;
    }

    /** @param array{project_id: string, client_email: string, private_key: string} $account */
    private function cacheKey(array $account): string
    {
        return 'firebase-access:'.hash('sha256', $account['client_email'].$account['private_key']);
    }
}
