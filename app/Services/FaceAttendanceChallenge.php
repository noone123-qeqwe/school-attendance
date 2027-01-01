<?php

namespace App\Services;

use App\Models\AttendanceSession;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class FaceAttendanceChallenge
{
    public const TTL_SECONDS = 70;
    public const FRAME_COUNT = 5;
    public const ENROLL_COUNT = 3;
    public const MIN_ELAPSED_MS = 3500;
    public const TURN_COUNT = 3;
    public const TURN_PICTURES = 3;
    public const TURN_TTL_SECONDS = 110;
    // At check-in the student first gets time to position the phone and the face.
    public const ATTENDANCE_TTL_SECONDS = 150;
    public const ATTENDANCE_TURN_TTL_SECONDS = 180;
    // After the camera part the phone still has to measure the place and send the pictures.
    public const SEND_SECONDS = 45;
    public const MAX_FRAME_LENGTH = 240000;

    public const ADMIT_INITIAL_TTL_SECONDS = 180;
    public const ADMIT_MAX_WINDOW_SECONDS = 420;

    public function admitScan(Request $request, AttendanceSession $session, string $token): void
    {
        $key = $this->scanKey($request, $token);
        Cache::add($key, (int) $session->id, self::ADMIT_INITIAL_TTL_SECONDS);
        Cache::add($key.':started_at', now()->timestamp, self::ADMIT_MAX_WINDOW_SECONDS);
    }

    /**
     * Keep an already-admitted scan usable once a student starts or retries, whichever method they try,
     * strictly bounded by ADMIT_MAX_WINDOW_SECONDS from initial scan and session_ends_at.
     */
    public function extendAdmittedScan(Request $request, AttendanceSession $session, string $token): void
    {
        $key = $this->scanKey($request, $token);
        if ((int) Cache::get($key, 0) !== (int) $session->id) {
            return;
        }
        $nowTs = now()->timestamp;
        $startedAt = (int) Cache::get($key.':started_at', $nowTs);
        $remainingCap = max(0, ($startedAt + self::ADMIT_MAX_WINDOW_SECONDS) - $nowTs);
        $remainingSession = max(0, $session->session_ends_at->timestamp - $nowTs);
        $ttl = min($remainingCap, $remainingSession);
        if ($ttl > 0) {
            Cache::put($key, (int) $session->id, $ttl);
        }
    }

    public function admittedSession(Request $request, string $token): int
    {
        return (int) Cache::get($this->scanKey($request, $token), 0);
    }

    public function issue(Request $request, AttendanceSession $session): array
    {
        $withTurns = $this->isStrictCheckIn($request->user(), $session);
        $remaining = max(1, min($this->attendanceSeconds($request->user(), $session), $session->session_ends_at->timestamp - now()->timestamp));
        $challenge = $this->buildChallenge($remaining);
        if ($withTurns) {
            $challenge['turns'] = $this->randomTurns();
        }
        Cache::put($this->attendanceTicketKey($request, $session), [
            'challenge' => $challenge,
            'binding' => $this->scanKey($request, $request->input('token')),
            'issued_at' => now()->getTimestampMs(),
            'expires_at' => now()->addSeconds($remaining + self::SEND_SECONDS)->getTimestampMs(),
        ], $remaining + self::SEND_SECONDS);

        return $challenge;
    }

    /** How long one face check-in may take, from opening the camera to sending the pictures. */
    public function attendanceSeconds(User $user, AttendanceSession $session): int
    {
        return $this->isStrictCheckIn($user, $session) ? self::ATTENDANCE_TURN_TTL_SECONDS : self::ATTENDANCE_TTL_SECONDS;
    }

    /** The server decides who needs head turns, so a page cannot leave them out. */
    public function needsHeadTurns(User $user): bool
    {
        return $this->isListed($user, 'turn_check_user_ids');
    }

    /**
     * Strict check-in opens on face and asks for head turns, because a photo held up to the camera cannot turn its head.
     * The student may still choose the fingerprint; the teacher of a test class then sees that no face was checked.
     */
    public function isStrictCheckIn(User $user, AttendanceSession $session): bool
    {
        return $this->isListed($user, 'attendance_strict_user_ids')
            || ($session->subject !== null && TestDataService::isTestClass($session->subject));
    }

    private function isListed(User $user, string $setting): bool
    {
        $ids = array_map('trim', explode(',', (string) config('face_match.'.$setting)));

        return in_array('*', $ids, true) || in_array((string) $user->getKey(), $ids, true);
    }

    /** @return list<string> Three turns in a random order, with at least one to each side. */
    private function randomTurns(): array
    {
        // 1 to 6 in three binary digits: every mix except three times the same side.
        $mix = random_int(1, 2 ** self::TURN_COUNT - 2);

        return array_map(fn (int $i): string => ($mix >> $i) & 1 ? 'left' : 'right', range(0, self::TURN_COUNT - 1));
    }

    /** @return array<string, list<string>> One frontal picture and one to three pictures of each turn. */
    public static function turnFrameRules(): array
    {
        $picture = ['string', 'max:'.self::MAX_FRAME_LENGTH];

        return [
            'turn_frames' => ['nullable', 'array'],
            'turn_frames.front' => ['nullable', ...$picture],
            'turn_frames.turns' => ['nullable', 'array', 'max:'.self::TURN_COUNT],
            'turn_frames.turns.*' => ['array', 'max:'.self::TURN_PICTURES],
            'turn_frames.turns.*.*' => ['required', ...$picture],
        ];
    }

    public function issueForLogin(Request $request, User $user, bool $unrecognizedDevice = false): array
    {
        $withTurns = $unrecognizedDevice && $this->needsHeadTurns($user);
        $ttl = $withTurns ? self::TURN_TTL_SECONDS : self::TTL_SECONDS;
        $challenge = $this->buildChallenge($ttl);
        if ($withTurns) {
            $challenge['turns'] = $this->randomTurns();
        }
        $request->session()->put('webauthn.face_login', [
            'user_id' => (int) $user->id,
            'challenge_hash' => hash('sha256', $challenge['id']),
        ]);
        $binding = $this->loginBinding($request);
        Cache::put($this->loginKey($user).':'.$binding, [
            'challenge' => $challenge,
            'binding' => $binding,
            'user_id' => (int) $user->id,
            'issued_at' => now()->getTimestampMs(),
            'expires_at' => now()->addSeconds($ttl)->getTimestampMs(),
        ], $ttl);

        return $challenge;
    }

    /** Caller holds the per-student/session verification lock. */
    public function consume(Request $request, AttendanceSession $session): ?array
    {
        return $this->consumeTicket(
            $this->attendanceTicketKey($request, $session),
            $this->scanKey($request, $request->input('token')),
            $request->input('face_challenge')
        );
    }

    /**
     * Non-consuming validation for progressive per-pose chunk uploads.
     *
     * @return array{poses: list<string>, turns: list<string>, remaining_seconds: int, binding: string}|null
     */
    public function inspect(Request $request, AttendanceSession $session): ?array
    {
        return $this->inspectTicket(
            $this->attendanceTicketKey($request, $session),
            $this->scanKey($request, (string) $request->input('token', '')),
            $request->input('face_challenge')
        );
    }

    /** Caller holds the per-account login verification lock. */
    public function consumeForLogin(Request $request, User $user): ?array
    {
        $binding = $this->verifiedLoginBinding($request, $user);
        $request->session()->forget(['webauthn.face_login', 'webauthn.face_binding']);

        return $binding === null ? null : $this->consumeTicket(
            $this->loginKey($user).':'.$binding,
            $binding,
            $request->input('face_challenge'),
            (int) $user->id
        );
    }

    /**
     * Non-consuming validation for progressive login face chunk uploads.
     *
     * @return array{poses: list<string>, turns: list<string>, remaining_seconds: int, binding: string}|null
     */
    public function inspectForLogin(Request $request, User $user): ?array
    {
        $binding = $this->verifiedLoginBinding($request, $user);

        return $binding === null ? null : $this->inspectTicket(
            $this->loginKey($user).':'.$binding,
            $binding,
            $request->input('face_challenge'),
            (int) $user->id
        );
    }

    private function verifiedLoginBinding(Request $request, User $user): ?string
    {
        $state = $request->session()->get('webauthn.face_login');
        $id = $request->input('face_challenge');
        if (!is_array($state) || (int) ($state['user_id'] ?? 0) !== (int) $user->id
            || !is_string($id) || !hash_equals((string) ($state['challenge_hash'] ?? ''), hash('sha256', $id))) {
            return null;
        }

        return $this->peekLoginBinding($request);
    }

    public function bindingForAttendance(Request $request): string
    {
        return $this->scanKey($request, (string) $request->input('token', ''));
    }

    public function bindingForLogin(Request $request): ?string
    {
        return $this->peekLoginBinding($request);
    }

    public function lockKey(User $user, AttendanceSession $session): string
    {
        return $this->key($user, $session).':verify';
    }

    public function loginLockKey(User $user): string
    {
        return $this->loginKey($user).':verify';
    }

    public function issueForEnrollment(Request $request, bool $approved, ?string $version): array
    {
        $challenge = [
            'id' => bin2hex(random_bytes(32)),
            'frame_count' => self::ENROLL_COUNT,
            'min_elapsed_ms' => self::MIN_ELAPSED_MS,
            'expires_in' => self::TTL_SECONDS,
        ];
        Cache::put($this->enrollmentKey($request), [
            'id' => $challenge['id'],
            'issued_at' => now()->getTimestampMs(),
            'approved' => $approved,
            'version' => $version,
        ], self::TTL_SECONDS);

        return $challenge;
    }

    public function consumeForEnrollment(Request $request): ?array
    {
        $key = $this->enrollmentKey($request);
        $id = $request->input('face_challenge');
        $ticket = Cache::get($key);
        if (!is_array($ticket) || !is_string($id) || !hash_equals($ticket['id'], $id)) {
            return null;
        }
        $age = now()->getTimestampMs() - $ticket['issued_at'];
        if ($age < self::MIN_ELAPSED_MS || $age >= self::TTL_SECONDS * 1000
            || !Cache::add($key.':used:'.hash('sha256', $id), true, self::TTL_SECONDS)) {
            return null;
        }

        return $ticket;
    }

    private function enrollmentKey(Request $request): string
    {
        return 'enroll_face:'.hash('sha256', $request->user()->id.'|'.$request->session()->getId());
    }

    private function buildChallenge(int $ttlSeconds): array
    {
        return [
            'id' => bin2hex(random_bytes(32)),
            'poses' => array_fill(0, self::FRAME_COUNT, 'front'),
            'frame_count' => self::FRAME_COUNT,
            'min_elapsed_ms' => self::MIN_ELAPSED_MS,
            'expires_in' => $ttlSeconds,
        ];
    }

    /** @return array{poses: list<string>, turns: list<string>, remaining_seconds: int, binding: string}|null */
    private function inspectTicket(string $key, string $expectedBinding, mixed $submittedId, ?int $expectedUserId = null): ?array
    {
        $ticket = Cache::get($key);
        if (!is_string($submittedId) || !is_array($ticket)
            || ($ticket['challenge']['poses'] ?? null) !== array_fill(0, self::FRAME_COUNT, 'front')
            || !hash_equals((string) ($ticket['binding'] ?? ''), $expectedBinding)
            || !hash_equals((string) ($ticket['challenge']['id'] ?? ''), $submittedId)
            || ($expectedUserId !== null && (int) ($ticket['user_id'] ?? 0) !== $expectedUserId)) {
            return null;
        }

        $now = now()->getTimestampMs();
        if ($now >= $ticket['expires_at']) {
            return null;
        }

        return [
            'poses' => $ticket['challenge']['poses'],
            'turns' => $ticket['challenge']['turns'] ?? [],
            'remaining_seconds' => max(1, (int) ceil(($ticket['expires_at'] - $now) / 1000)),
            'binding' => $expectedBinding,
        ];
    }

    private function peekLoginBinding(Request $request): ?string
    {
        $token = $request->session()->get('webauthn.face_binding');
        if (!is_string($token) || $token === '') {
            return null;
        }

        return 'login_face:'.hash('sha256', $token);
    }

    private function consumeTicket(string $key, string $expectedBinding, mixed $submittedId, ?int $expectedUserId = null): ?array
    {
        $ticket = Cache::get($key);
        if (!is_string($submittedId) || !is_array($ticket)
            || ($ticket['challenge']['poses'] ?? null) !== array_fill(0, self::FRAME_COUNT, 'front')
            || !hash_equals((string) ($ticket['binding'] ?? ''), $expectedBinding)
            || !hash_equals((string) ($ticket['challenge']['id'] ?? ''), $submittedId)
            || ($expectedUserId !== null && (int) ($ticket['user_id'] ?? 0) !== $expectedUserId)) {
            return null;
        }

        Cache::forget($key);
        $now = now()->getTimestampMs();
        if ($now - $ticket['issued_at'] < self::MIN_ELAPSED_MS || $now >= $ticket['expires_at']) {
            return null;
        }

        return $ticket['challenge']['poses'];
    }

    private function attendanceTicketKey(Request $request, AttendanceSession $session): string
    {
        // Keep the verification lock per account, but isolate tickets per signed-in browser and scan.
        return $this->key($request->user(), $session).':'.$this->bindingForAttendance($request);
    }

    private function key(User $user, AttendanceSession $session): string
    {
        return 'qr_face_challenge:'.$user->id.':'.$session->id;
    }

    private function loginKey(User $user): string
    {
        return 'login_face_challenge:'.$user->id;
    }

    private function loginBinding(Request $request): string
    {
        $session = $request->session();
        $token = $session->get('webauthn.face_binding');
        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(16));
            $session->put('webauthn.face_binding', $token);
        }

        return 'login_face:'.hash('sha256', $token);
    }

    private function scanKey(Request $request, string $token): string
    {
        return 'qr_face_scan:'.hash('sha256', $request->user()->id.'|'.$request->session()->getId().'|'.$token);
    }
}
