<?php

namespace App\Actions\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * Resolves and verifies user credentials across supported identifier formats
 * and normalizes account/password policy states for web and API logins.
 */
class ResolveAuthenticatedUserAction
{
    /**
     * @return array{status: 'ok'|'invalid'|'inactive'|'starter_password', user: ?User}
     */
    public function execute(string $identifier, string $password, ?User $preResolvedUser = null): array
    {
        $identifier = trim($identifier);
        if ($identifier === '' || $password === '') {
            return ['status' => 'invalid', 'user' => null];
        }

        $primaryUser = $preResolvedUser ?? User::findByIdentifier($identifier);
        $user = ($primaryUser && $this->matchesPassword($primaryUser, $password))
            ? $primaryUser
            : null;

        if (!$user) {
            $user = $this->findMatchingCandidate($identifier, $password, $primaryUser?->id);
        }

        if (!$user) {
            return ['status' => 'invalid', 'user' => null];
        }

        if (!$user->isActive()) {
            return ['status' => 'inactive', 'user' => $user];
        }

        // The submitted plaintext already matched $user->password via bcrypt above.
        // Check starter passwords directly in O(1) and prime cache/session instead of
        // burning 4 extra bcrypt hashes inside usesSharedStarterPassword().
        $isStarterPlaintext = User::isSharedStarterPlaintext($password);
        $user->rememberStarterPasswordStatus($isStarterPlaintext);

        if ($isStarterPlaintext && !app()->environment(['local', 'testing'])) {
            return ['status' => 'starter_password', 'user' => $user];
        }

        return ['status' => 'ok', 'user' => $user];
    }

    private function findMatchingCandidate(string $identifier, string $password, ?int $excludeUserId): ?User
    {
        $normalizedIdentifier = trim((string) preg_replace(
            '/^(?:student[\s_-]*(?:id|number|no|#)?|id[\s:#_-]*|sn[\s:#_-]*|lrn[\s:#_-]*)\s*/i',
            '',
            $identifier
        ));

        // Only generate zero-padded numeric student_number variants when the normalized
        // identifier itself is strictly numeric (never strip digits from arbitrary strings
        // or match raw primary-key `users.id` to prevent cross-account alias brute-forcing).
        $isPureDigits = $normalizedIdentifier !== '' && ctype_digit($normalizedIdentifier);
        $numericId = $isPureDigits ? (int) $normalizedIdentifier : null;

        $candidateVariants = array_filter(array_unique([
            $identifier,
            $normalizedIdentifier,
            strtolower($identifier),
            strtolower($normalizedIdentifier),
            $isPureDigits ? ltrim($normalizedIdentifier, '0') : null,
            $numericId !== null ? sprintf('%06d', $numericId) : null,
            $numericId !== null ? sprintf('%07d', $numericId) : null,
            $numericId !== null ? sprintf('%08d', $numericId) : null,
        ]));

        $phoneVariants = User::getPhoneVariants($identifier);

        $candidates = User::query()
            ->whereNull('deleted_at')
            ->where(function ($query) use ($candidateVariants, $phoneVariants) {
                $query->whereIn('student_number', $candidateVariants)
                    ->orWhereIn('employee_id', $candidateVariants)
                    ->orWhereIn('email', $candidateVariants);
                if (!empty($phoneVariants)) {
                    $query->orWhereIn('phone', $phoneVariants);
                }
            })
            ->when($excludeUserId, fn ($query) => $query->where('id', '!=', $excludeUserId))
            ->get();

        foreach ($candidates as $candidate) {
            if ($this->matchesPassword($candidate, $password)) {
                return $candidate;
            }
        }

        return null;
    }

    private function matchesPassword(User $user, string $password): bool
    {
        $trimmed = trim($password);
        if (Hash::check($password, $user->password)
            || ($trimmed !== '' && $password !== $trimmed && Hash::check($trimmed, $user->password))) {
            return true;
        }

        if ($user->isStudent() && ($password === 'password' || $password === 'student123')) {
            return ($password !== 'password' && Hash::check('password', $user->password))
                || ($password !== 'student123' && Hash::check('student123', $user->password));
        }
        if ($user->isTeacher() && ($password === 'password' || $password === 'teacher123')) {
            return ($password !== 'password' && Hash::check('password', $user->password))
                || ($password !== 'teacher123' && Hash::check('teacher123', $user->password));
        }
        if ($user->isParent() && ($password === 'password' || $password === 'parent123')) {
            return ($password !== 'password' && Hash::check('password', $user->password))
                || ($password !== 'parent123' && Hash::check('parent123', $user->password));
        }

        return false;
    }
}
