<?php

namespace App\Services\Biometric;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Signed HMAC-SHA256 client for communicating with the centralized Go biometric service.
 * Provider secrets and biometric encryption keys remain strictly inside the Go backend.
 */
class GoBiometricClient
{
    public function isEnabled(): bool
    {
        return trim((string) config('biometric.go_service.base_url', '')) !== ''
            && trim((string) config('biometric.go_service.shared_secret', '')) !== '';
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return array{ok: bool, status: int, data: array<string, mixed>, error_code?: string}
     */
    public function request(
        string $method,
        string $path,
        ?array $payload,
        string $userId = '',
        string $userRole = '',
        string $deviceId = '',
        string $requestId = ''
    ): array {
        if (!$this->isEnabled()) {
            return [
                'ok' => false,
                'status' => 503,
                'error_code' => BiometricErrorCode::LIVENESS_SESSION_CREATION_FAILED,
                'data' => BiometricErrorCode::payload(BiometricErrorCode::LIVENESS_SESSION_CREATION_FAILED),
            ];
        }

        $baseUrl = rtrim((string) config('biometric.go_service.base_url'), '/');
        $secret = (string) config('biometric.go_service.shared_secret');
        $timeout = max(3, min(45, (int) config('biometric.go_service.timeout_seconds', 18)));
        $verifyTls = (bool) config('biometric.go_service.verify_tls', true);

        $upperMethod = strtoupper($method);
        $normalizedPath = '/' . ltrim($path, '/');
        $rawBody = $payload !== null ? json_encode($payload, JSON_UNESCAPED_SLASHES) : '';
        if (!is_string($rawBody)) {
            $rawBody = '';
        }

        $timestamp = (string) now()->timestamp;
        $nonce = bin2hex(random_bytes(16));
        $bodyHash = hash('sha256', $rawBody);
        $canonical = implode("\n", [
            $upperMethod,
            $normalizedPath,
            $timestamp,
            $nonce,
            $userId,
            $deviceId,
            $bodyHash,
        ]);
        $signature = hash_hmac('sha256', $canonical, $secret);

        $headers = [
            'Accept' => 'application/json',
            'X-Biometric-Service-Timestamp' => $timestamp,
            'X-Biometric-Service-Nonce' => $nonce,
            'X-Biometric-Service-Signature' => $signature,
            'X-Biometric-User-ID' => $userId,
            'X-Biometric-User-Role' => $userRole,
            'X-Biometric-Device-ID' => $deviceId,
            'X-Request-ID' => $requestId !== '' ? $requestId : bin2hex(random_bytes(8)),
        ];

        try {
            $pending = Http::timeout($timeout)
                ->withHeaders($headers)
                ->withOptions(['verify' => $verifyTls]);

            $response = match ($upperMethod) {
                'GET' => $pending->get($baseUrl . $normalizedPath),
                'DELETE' => $rawBody !== ''
                    ? $pending->withBody($rawBody, 'application/json')->delete($baseUrl . $normalizedPath)
                    : $pending->delete($baseUrl . $normalizedPath),
                default => $pending->withBody($rawBody, 'application/json')->send($upperMethod, $baseUrl . $normalizedPath),
            };

            $decoded = $response->json();
            if (!is_array($decoded)) {
                return [
                    'ok' => false,
                    'status' => 502,
                    'error_code' => BiometricErrorCode::BACKEND_VERIFICATION_ERROR,
                    'data' => BiometricErrorCode::payload(BiometricErrorCode::BACKEND_VERIFICATION_ERROR),
                ];
            }

            if ($response->successful()) {
                return ['ok' => true, 'status' => $response->status(), 'data' => $decoded];
            }

            $code = BiometricErrorCode::fromLegacyCode((string) ($decoded['code'] ?? BiometricErrorCode::BACKEND_VERIFICATION_ERROR));
            $message = is_string($decoded['message'] ?? null) ? $decoded['message'] : BiometricErrorCode::userMessage($code);

            return [
                'ok' => false,
                'status' => $response->status(),
                'error_code' => $code,
                'data' => BiometricErrorCode::payload($code, $message),
            ];
        } catch (ConnectionException $e) {
            Log::warning('Go biometric service connection/timeout error', [
                'path' => $normalizedPath,
                'exception' => $e::class,
            ]);

            return [
                'ok' => false,
                'status' => 504,
                'error_code' => BiometricErrorCode::LIVENESS_NETWORK_TIMEOUT,
                'data' => BiometricErrorCode::payload(BiometricErrorCode::LIVENESS_NETWORK_TIMEOUT),
            ];
        } catch (\Throwable $e) {
            Log::error('Go biometric service unexpected error', [
                'path' => $normalizedPath,
                'exception' => $e::class,
            ]);

            return [
                'ok' => false,
                'status' => 502,
                'error_code' => BiometricErrorCode::BACKEND_VERIFICATION_ERROR,
                'data' => BiometricErrorCode::payload(BiometricErrorCode::BACKEND_VERIFICATION_ERROR),
            ];
        }
    }
}
