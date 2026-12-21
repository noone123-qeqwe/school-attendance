<?php

namespace App\Http\Controllers;

use App\Services\BiometricReauthGrantService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class BiometricReauthController extends Controller
{
    public function verify(Request $request, BiometricReauthGrantService $grants): JsonResponse
    {
        $scope = $request->input('scope', 'webauthn.register');
        if (!is_string($scope) || strlen($scope) > 100 || !$grants->isAllowedScope($scope)) {
            return $this->failure('That sensitive action cannot be authorized here.', 422, 'INVALID_REAUTHORIZATION_SCOPE');
        }

        $password = $request->input('current_password');
        if ($password === null || $password === '') {
            $existing = $grants->existing($request, $request->user(), $scope);
            if ($existing) {
                return $this->success($scope, $existing);
            }

            $code = $grants->failureCode($request, $scope);
            $message = match ($code) {
                'REAUTHORIZATION_EXPIRED' => 'Your verification session has expired. Please verify your identity again.',
                'REAUTHORIZATION_REVOKED' => 'Your verification session has ended. Please verify your identity again.',
                default => 'Confirm your account password to continue.',
            };
            return $this->failure($message, 403, $code);
        }

        if (!is_string($password) || strlen($password) > 1024) {
            return $this->failure('Enter your current account password to continue.', 422, 'REAUTHENTICATION_REQUIRED');
        }

        $key = 'biometric-reauth:'.$request->user()->getAuthIdentifier();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return $this->failure('Too many incorrect attempts. Please try again in a few minutes.', 429, 'REAUTHENTICATION_RATE_LIMITED');
        }
        if (!Hash::check($password, (string) $request->user()->getAuthPassword())) {
            RateLimiter::hit($key, 300);
            return $this->failure('The password you entered is incorrect. Please try again.', 422, 'REAUTHENTICATION_FAILED');
        }

        RateLimiter::clear($key);
        return $this->success($scope, $grants->issue($request, $request->user(), $scope));
    }

    public function revoke(Request $request, BiometricReauthGrantService $grants): JsonResponse
    {
        $scope = $request->input('scope');
        $token = $request->header('X-Biometric-Authorization') ?: $request->input('_biometric_reauth_token');
        if (!is_string($scope) || !$grants->isAllowedScope($scope)) {
            return $this->failure('That sensitive action cannot be revoked here.', 422, 'INVALID_REAUTHORIZATION_SCOPE');
        }
        if (!$grants->revoke($request, $request->user(), $scope, is_string($token) ? $token : null)) {
            return $this->failure('This password confirmation is already expired or revoked.', 409, 'REAUTHORIZATION_REVOKED');
        }

        return response()->json(['success' => true])->header('Cache-Control', 'private, no-store');
    }

    private function success(string $scope, array $grant): JsonResponse
    {
        return response()->json([
            'success' => true,
            'scope' => $scope,
            'token' => $grant['token'],
            'expires_at' => $grant['expires_at'],
        ])->header('Cache-Control', 'private, no-store');
    }

    private function failure(string $message, int $status, string $code): JsonResponse
    {
        return response()->json(['success' => false, 'code' => $code, 'message' => $message], $status)
            ->header('Cache-Control', 'private, no-store');
    }
}
