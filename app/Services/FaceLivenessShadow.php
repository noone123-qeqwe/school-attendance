<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Temporary test of candidate anti-spoof models on real sign-in frames.
 *
 * Runs after the response has been sent, for listed accounts only, and records
 * numbers only. Frames are never stored, and no face check reads these scores.
 */
class FaceLivenessShadow
{
    private const TIMEOUT_SECONDS = 12;

    private const NUMBERS = ['mn3', 'v2', 'v1se', 'width', 'height', 'face_width', 'brightness', 'contrast', 'sharpness'];

    /** @param array<mixed> $frames data URIs by frame index */
    public function later(User $user, array $frames, string $attempt, string $stage, string $outcome): void
    {
        try {
            if (!$this->enabledFor($user) || $frames === []) {
                return;
            }
            app()->terminating(function () use ($user, $frames, $attempt, $stage, $outcome): void {
                $this->record($user, $frames, $attempt, $stage, $outcome);
            });
        } catch (\Throwable) {
            // This test must never change or interrupt a sign-in.
        }
    }

    public function enabledFor(User $user): bool
    {
        $ids = array_map('trim', explode(',', (string) config('face_match.shadow_user_ids')));
        $until = (string) config('face_match.shadow_until');
        $models = (array) config('face_match.shadow_models');

        return in_array((string) $user->getKey(), $ids, true)
            && $until !== '' && now()->lte(Carbon::parse($until)->endOfDay())
            && $models !== []
            && array_filter($models, static fn ($path): bool => !is_string($path) || !is_readable($path)) === [];
    }

    private function record(User $user, array $frames, string $attempt, string $stage, string $outcome): void
    {
        try {
            $encoded = [];
            foreach ($frames as $index => $uri) {
                $comma = is_string($uri) ? strpos($uri, ';base64,') : false;
                if (is_int($index) && $index >= 0 && $index < FaceAttendanceChallenge::FRAME_COUNT && $comma !== false) {
                    $encoded[(string) $index] = substr($uri, $comma + 8);
                }
            }
            if ($encoded === []) {
                return;
            }

            $result = app(FaceMatcherProcess::class)->run([
                'mode' => 'shadow_liveness',
                'detector_model' => (string) config('face_match.detector_model'),
                'pad_model' => (string) config('face_match.attendance_pad_model'),
                'shadow_models' => (array) config('face_match.shadow_models'),
                'frames_by_index' => $encoded,
            ], self::TIMEOUT_SECONDS);

            $scores = [];
            foreach ((array) ($result['scores'] ?? []) as $index => $values) {
                $numbers = array_filter(
                    array_intersect_key((array) $values, array_flip(self::NUMBERS)),
                    static fn ($value): bool => is_int($value) || is_float($value)
                );
                $scores[(int) $index] = $numbers !== [] ? $numbers : ['error' => substr((string) ($values['error'] ?? 'UNKNOWN'), 0, 40)];
            }

            activity('face-liveness-test')->causedBy($user)->withProperties([
                'attempt' => substr(hash('sha256', $attempt), 0, 12),
                'stage' => $stage,
                'outcome' => $outcome,
                'scores' => $scores,
                'error' => $scores === [] ? (string) ($result['code'] ?? 'NO_RESULT') : null,
            ])->log('Anti-spoof model test');
        } catch (\Throwable) {
            // This test must never change or interrupt a sign-in.
        }
    }
}
