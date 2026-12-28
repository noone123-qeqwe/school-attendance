<?php

namespace App\Services;

use App\Models\FaceBiometricEnrollment;
use App\Models\ProfileFacePhoto;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Identical twins may both register a face once an admin confirms them.
 *
 * A face scan cannot tell them apart for certain, so their face checks need two more things:
 * the live face must be closer to their own saved face than to their twin's, and the check
 * must come from a phone that already belongs to their account.
 */
class FaceTwinService
{
    /** @return list<int> */
    public function twinIds(int $userId): array
    {
        return DB::table('face_twin_links')
            ->where('first_user_id', $userId)->orWhere('second_user_id', $userId)
            ->get(['first_user_id', 'second_user_id'])
            ->map(fn (object $link): int => (int) ((int) $link->first_user_id === $userId ? $link->second_user_id : $link->first_user_id))
            ->values()->all();
    }

    /** @return Collection<int, User> */
    public function twins(User $user): Collection
    {
        return User::withTrashed()->whereIn('id', $this->twinIds((int) $user->id))->orderBy('name')->get();
    }

    public function link(User $user, User $twin, User $admin): void
    {
        DB::table('face_twin_links')->insertOrIgnore($this->pair($user, $twin) + [
            'approved_by' => $admin->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->log($user, $twin, $admin, 'Confirmed two students as identical twins');
    }

    /** Refused while both faces are registered: without the link nothing would keep them apart. */
    public function unlink(User $user, User $twin, User $admin): bool
    {
        if ($this->withFace([(int) $user->id, (int) $twin->id])->count() === 2) {
            return false;
        }
        if (DB::table('face_twin_links')->where($this->pair($user, $twin))->delete() > 0) {
            $this->log($user, $twin, $admin, 'Removed the identical twins confirmation');
        }

        return true;
    }

    /** People without a confirmed twin may use any phone, as before. */
    public function mayUseThisPhone(Request $request, User $user): bool
    {
        return $this->twinIds((int) $user->id) === []
            || ($request->hasSession() && app(LoginDeviceProof::class)->isRecognized($request, $user))
            || app(DeviceBindingService::class)->isCurrentDevice($user, $request);
    }

    /**
     * Saved faces of the twins, sent to the matcher along with the person's own.
     *
     * @return array{rival_embeddings?: list<string>}
     */
    public function matcherPayload(int $userId): array
    {
        $faces = [];
        $twinIds = $this->withFace($this->twinIds($userId))->all();
        $saved = $twinIds === [] ? [] : FaceBiometricEnrollment::whereIn('user_id', $twinIds)->pluck('template_ciphertext', 'user_id');
        foreach ($saved as $id => $ciphertext) {
            array_push($faces, ...(app(FaceReferenceEmbeddingCache::class)->storedEmbeddings($ciphertext, (int) $id) ?? []));
        }

        return $faces === [] ? [] : ['rival_embeddings' => $faces];
    }

    /** False when a twin has a registered face and the live face was not clearly this person's. */
    public function isClearlyThisPerson(int $userId, array $matcherResult): bool
    {
        if ($this->withFace($this->twinIds($userId))->isEmpty()) {
            return true;
        }
        $margin = $matcherResult['twin_margin'] ?? null;

        return is_numeric($margin) && (float) $margin >= max(0.02, (float) config('face_match.twin_margin'));
    }

    /** @param list<int> $userIds @return Collection<int, int> */
    private function withFace(array $userIds): Collection
    {
        return $userIds === [] ? collect() : ProfileFacePhoto::whereIn('user_id', $userIds)
            ->where('source_path', ProfileFacePhotoService::CAMERA_ENROLLMENT_SOURCE)
            ->pluck('user_id');
    }

    /** @return array{first_user_id: int, second_user_id: int} */
    private function pair(User $user, User $twin): array
    {
        return [
            'first_user_id' => min((int) $user->id, (int) $twin->id),
            'second_user_id' => max((int) $user->id, (int) $twin->id),
        ];
    }

    private function log(User $user, User $twin, User $admin, string $message): void
    {
        activity('biometric')->causedBy($admin)->performedOn($user)->withProperties([
            'students' => [$user->name, $twin->name],
            'student_ids' => [$user->id, $twin->id],
        ])->log($message);
    }
}
