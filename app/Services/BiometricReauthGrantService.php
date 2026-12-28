<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Stores short-lived, action-scoped password confirmation grants in the
 * authenticated Laravel session. Raw passwords are never stored or returned.
 */
class BiometricReauthGrantService
{
    /** One confirmation covers all of these until it expires. */
    public const ADMIN_SCOPE = 'admin.sensitive';

    private const GRANTS_KEY = 'biometric_reauth.grants';
    private const FAILURES_KEY = 'biometric_reauth.failures';
    private const REVOKED_KEY = 'biometric_reauth.revoked';

    /** @var array<string, list<string>> */
    private const SCOPES = [
        'profile.face.start' => [
            'profile.face.start',
            'profile.face.enroll',
            'biometrics.face.enroll.session',
            'biometrics.face.enroll.complete',
            'api.biometrics.face.enroll.session',
            'api.biometrics.face.enroll.complete',
        ],
        'profile.image.delete' => ['profile.image.delete', 'profile.image.remove'],
        'profile.face.withdraw' => [
            'profile.face.withdraw',
            'biometrics.face.enrollment.delete',
            'api.biometrics.face.enrollment.delete',
        ],
        'student.face-attendance-consent.withdraw' => ['student.face-attendance-consent.withdraw'],
        'webauthn.register' => ['webauthn.register.options', 'webauthn.register'],
        'webauthn.rename' => ['webauthn.rename'],
        'webauthn.remove' => ['webauthn.remove'],
        'native_biometric.register' => ['biometric.native.register.challenge', 'biometric.native.register'],
        'native_biometric.replace' => ['biometric.native.replace.challenge', 'biometric.native.replace'],
        'native_biometric.revoke' => ['biometric.native.revoke'],
        'recovery.generate' => ['recovery.generate'],
        'device.bind' => ['device.bind'],
        'device.unlock' => ['device.unlock'],
        'device.unbind' => ['device.unbind'],
        self::ADMIN_SCOPE => [
            'admin.admin.store',
            'admin.admin.update',
            'admin.admin.destroy',
            'admin.admin.deactivate',
            'admin.admin.reactivate',
            'admin.roles.update',
            'admin.user.reset_password',
            'admin.settings.update',
            'admin.backups.download',
            'admin.backups.restore',
            'admin.backups.upload-restore',
            'admin.backups.destroy',
        ],
        'admin.student.face-attendance-consent.store' => ['admin.student.face-attendance-consent.store'],
        'admin.student.face-attendance-consent.destroy' => ['admin.student.face-attendance-consent.destroy'],
        'admin.student.face-twins.store' => ['admin.student.face-twins.store'],
        'admin.student.face-twins.destroy' => ['admin.student.face-twins.destroy'],
    ];

    /** These are granted for one student at a time. */
    private const STUDENT_SCOPES = ['admin.student.face-attendance-consent.', 'admin.student.face-twins.'];

    public function isAllowedScope(string $scope): bool
    {
        return (array_key_exists($scope, self::SCOPES)
                && !Str::startsWith($scope, self::STUDENT_SCOPES))
            || preg_match('/\Aadmin\.student\.(?:face-attendance-consent|face-twins)\.(?:store|destroy):[1-9][0-9]*\z/D', $scope) === 1;
    }

    public function scopeForRouteName(?string $routeName, ?string $resourceId = null): ?string
    {
        if (!is_string($routeName) || $routeName === '') {
            return null;
        }

        foreach (self::SCOPES as $scope => $routes) {
            if (in_array($routeName, $routes, true)) {
                if (Str::startsWith($scope, self::STUDENT_SCOPES)) {
                    return is_string($resourceId) && preg_match('/\A[1-9][0-9]*\z/D', $resourceId) === 1
                        ? $scope.':'.$resourceId
                        : null;
                }
                return $scope;
            }
        }

        return null;
    }

    public function scopeForRequest(Request $request, ?string $routeName = null): ?string
    {
        $routeName ??= $request->route()?->getName();
        $resource = $request->route('student');
        if (is_object($resource) && method_exists($resource, 'getRouteKey')) {
            $resource = $resource->getRouteKey();
        }

        return $this->scopeForRouteName($routeName, is_scalar($resource) ? (string) $resource : null);
    }

    public function shouldRevokeAfterSuccess(?string $routeName): bool
    {
        if (!is_string($routeName) || in_array($routeName, [
            ...self::SCOPES[self::ADMIN_SCOPE],
            'profile.face.start',
            'biometrics.face.enroll.session',
            'api.biometrics.face.enroll.session',
            'webauthn.register.options',
            'biometric.native.register.challenge',
            'biometric.native.replace.challenge',
        ], true)) {
            return false;
        }

        foreach (self::SCOPES as $routes) {
            if (in_array($routeName, $routes, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return array{token: string, expires_at: int} */
    public function issue(Request $request, User $user, string $scope): array
    {
        abort_unless($this->isAllowedScope($scope), 422);

        $now = now()->timestamp;
        $ttl = max(30, min(900, (int) config('biometric.reauth_ttl_seconds', 300)));
        $token = bin2hex(random_bytes(32));
        $grants = $request->session()->get(self::GRANTS_KEY, []);
        $grant = is_array($grants) ? ($grants[$scope] ?? null) : null;
        if (is_array($grant) && is_string($grant['token_hash'] ?? null)) {
            $this->rememberRevoked($request, $grant['token_hash'], max($now + 30, (int) ($grant['expires_at'] ?? 0)));
        }

        $expiresAt = $now + $ttl;
        $grants = is_array($grants) ? $grants : [];
        $grants[$scope] = [
            'user_id' => (int) $user->getAuthIdentifier(),
            'session_hash' => hash('sha256', $request->session()->getId()),
            'password_hash' => hash('sha256', (string) $user->getAuthPassword()),
            'token_hash' => hash('sha256', $token),
            'token_encrypted' => Crypt::encryptString($token),
            'issued_at' => $now,
            'expires_at' => $expiresAt,
        ];
        $request->session()->put(self::GRANTS_KEY, $grants);
        $this->clearFailure($request, $scope);

        return ['token' => $token, 'expires_at' => $expiresAt];
    }

    /** @return array{token: string, expires_at: int}|null */
    public function existing(Request $request, User $user, string $scope): ?array
    {
        $grant = $this->validGrant($request, $user, $scope);
        if (!$grant) {
            return null;
        }

        try {
            $token = Crypt::decryptString((string) $grant['token_encrypted']);
        } catch (\Throwable) {
            $this->removeGrant($request, $scope);
            $this->setFailure($request, $scope, 'REAUTHORIZATION_REVOKED');
            return null;
        }

        return ['token' => $token, 'expires_at' => (int) $grant['expires_at']];
    }

    /** @return array{allowed: bool, code: string} */
    public function authorize(Request $request, User $user, ?string $routeName, ?string $token): array
    {
        $scope = $this->scopeForRequest($request, $routeName);
        if (!$scope) {
            return ['allowed' => false, 'code' => 'REAUTHORIZATION_REQUIRED'];
        }

        $grant = $this->validGrant($request, $user, $scope);
        if (!$grant) {
            return ['allowed' => false, 'code' => $this->failureCode($request, $scope)];
        }
        if (!is_string($token) || $token === '') {
            return ['allowed' => false, 'code' => 'REAUTHENTICATION_REQUIRED'];
        }

        $hash = hash('sha256', $token);
        if (hash_equals((string) $grant['token_hash'], $hash)) {
            return ['allowed' => true, 'code' => ''];
        }

        $revoked = $request->session()->get(self::REVOKED_KEY, []);
        if (is_array($revoked) && (int) ($revoked[$hash] ?? 0) > now()->timestamp) {
            return ['allowed' => false, 'code' => 'REAUTHORIZATION_REVOKED'];
        }

        return ['allowed' => false, 'code' => 'REAUTHENTICATION_REQUIRED'];
    }

    public function failureCode(Request $request, string $scope): string
    {
        $failures = $request->session()->get(self::FAILURES_KEY, []);
        $failure = is_array($failures) ? ($failures[$scope] ?? null) : null;
        return is_array($failure) && in_array($failure['code'] ?? null,
            ['REAUTHORIZATION_EXPIRED', 'REAUTHORIZATION_REVOKED'], true)
            ? $failure['code']
            : 'REAUTHENTICATION_REQUIRED';
    }

    public function revoke(Request $request, User $user, string $scope, ?string $token): bool
    {
        if (!$this->isAllowedScope($scope) || !is_string($token) || $token === '') {
            return false;
        }

        $grant = $this->validGrant($request, $user, $scope);
        if (!$grant || !hash_equals((string) $grant['token_hash'], hash('sha256', $token))) {
            return false;
        }

        $this->rememberRevoked($request, (string) $grant['token_hash'], (int) $grant['expires_at']);
        $this->removeGrant($request, $scope);
        $this->setFailure($request, $scope, 'REAUTHORIZATION_REVOKED');
        return true;
    }

    private function validGrant(Request $request, User $user, string $scope): ?array
    {
        if (!$this->isAllowedScope($scope)) {
            return null;
        }

        $grants = $request->session()->get(self::GRANTS_KEY, []);
        $grant = is_array($grants) ? ($grants[$scope] ?? null) : null;
        if (!is_array($grant)) {
            return null;
        }

        if ((int) ($grant['expires_at'] ?? 0) <= now()->timestamp) {
            $this->removeGrant($request, $scope);
            $this->setFailure($request, $scope, 'REAUTHORIZATION_EXPIRED');
            return null;
        }

        $validIdentity = (int) ($grant['user_id'] ?? 0) === (int) $user->getAuthIdentifier()
            && is_string($grant['session_hash'] ?? null)
            && hash_equals($grant['session_hash'], hash('sha256', $request->session()->getId()))
            && is_string($grant['password_hash'] ?? null)
            && hash_equals($grant['password_hash'], hash('sha256', (string) $user->getAuthPassword()));
        if (!$validIdentity) {
            $this->removeGrant($request, $scope);
            $this->setFailure($request, $scope, 'REAUTHORIZATION_REVOKED');
            return null;
        }

        return $grant;
    }

    private function removeGrant(Request $request, string $scope): void
    {
        $grants = $request->session()->get(self::GRANTS_KEY, []);
        if (!is_array($grants)) {
            return;
        }
        unset($grants[$scope]);
        $request->session()->put(self::GRANTS_KEY, $grants);
    }

    private function setFailure(Request $request, string $scope, string $code): void
    {
        $failures = $request->session()->get(self::FAILURES_KEY, []);
        $failures = is_array($failures) ? $failures : [];
        $failures[$scope] = ['code' => $code, 'at' => now()->timestamp];
        $request->session()->put(self::FAILURES_KEY, $failures);
    }

    private function clearFailure(Request $request, string $scope): void
    {
        $failures = $request->session()->get(self::FAILURES_KEY, []);
        if (!is_array($failures)) {
            return;
        }
        unset($failures[$scope]);
        $request->session()->put(self::FAILURES_KEY, $failures);
    }

    private function rememberRevoked(Request $request, string $hash, int $expiresAt): void
    {
        $revoked = $request->session()->get(self::REVOKED_KEY, []);
        $revoked = is_array($revoked) ? $revoked : [];
        $now = now()->timestamp;
        foreach ($revoked as $key => $expiry) {
            if ((int) $expiry <= $now) {
                unset($revoked[$key]);
            }
        }
        $revoked[$hash] = max($now + 30, $expiresAt);
        $request->session()->put(self::REVOKED_KEY, $revoked);
    }
}
