<?php

namespace Tests;

trait SignsLoginDeviceChallenges
{
    private function deviceKey(): \OpenSSLAsymmetricKey
    {
        $config = tempnam(sys_get_temp_dir(), 'attendance-device-');
        try {
            file_put_contents($config, "[req]\n");
            return openssl_pkey_new([
                'config' => $config,
                'private_key_type' => OPENSSL_KEYTYPE_RSA,
                'private_key_bits' => 2048,
            ]);
        } finally {
            unlink($config);
        }
    }

    private function deviceProof(\OpenSSLAsymmetricKey $key, string $purpose): array
    {
        $route = match ($purpose) {
            'authorize' => 'device.usage.challenge',
            'api' => 'api.device.challenge',
            default => 'login.device.challenge',
        };
        $response = $this->withCredentials()->withCookie(config('session.cookie'), app('session')->getId())
            ->postJson(route($route), ['purpose' => $purpose])->assertOk();
        $challenge = $response->json('challenge');
        $this->assertTrue(openssl_sign($challenge, $signature, $key, OPENSSL_ALGO_SHA256));
        return [
            'challenge' => $challenge,
            'public_key' => preg_replace('/-----[^-]+-----|\s/', '', openssl_pkey_get_details($key)['key']),
            'signature' => base64_encode($signature),
        ];
    }

    private function authorizeBrowser(string $password, ?\OpenSSLAsymmetricKey $key = null, string $label = 'Phone'): void
    {
        $proof = $this->deviceProof($key ?? $this->deviceKey(), 'authorize');
        $response = $this->postJson(route('device.usage.choose'), $proof + compact('password', 'label'))
            ->assertOk()->assertSessionHas('device_usage.mode', 'personal')
            ->assertSessionHas('device_usage.remember', false)->assertCookieMissing(auth()->getRecallerName());
        $this->withCookie(config('session.cookie'), $response->getCookie(config('session.cookie'))->getValue());
    }
}
