<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

final class FaceEvidenceGuard
{
    /** Reject reuse of even one camera frame across attempts for this account. */
    public function claim(int $userId, array $hashes): bool
    {
        if (!$hashes || count(array_unique($hashes)) !== count($hashes)) {
            return false;
        }

        foreach ($hashes as $hash) {
            $key = hash_hmac('sha256', $userId.':'.$hash, (string) config('app.key'));
            if (!Cache::add('face_evidence:'.$key, true, 600)) {
                return false;
            }
        }

        return true;
    }
}
