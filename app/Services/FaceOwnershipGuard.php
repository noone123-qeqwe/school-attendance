<?php

namespace App\Services;

use App\Exceptions\FaceAlreadyRegisteredException;
use App\Models\FaceBiometricEnrollment;
use App\Models\ProfileFacePhoto;
use App\Models\User;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * One face belongs to one account.
 *
 * A new scan is compared with the saved face of every other account, which gives far more chances
 * of a wrong match than a sign-in does. It therefore uses its own, stricter limit.
 */
class FaceOwnershipGuard
{
    /** Same shared part and offset as scripts/face_average.py. FaceOwnershipTest keeps the two equal. */
    public const HANDICAP = 0.058;
    public const AVERAGE = '8peWvR9dmTzOg7A8glsMPY+OIz2AuL08e52kOyKT1jpT4re8CJfQPK50oLyeUnA8u5WuPFFqg7vJ35M8b+uNu3EYLb28vg+9Bttpvadxo7w7RCC8zinCOg9j07uaxsq8+iyqOvOLYTupNo+6z8GKPLFrNDxro388r4g+PPgNdj2TjRg8W1EoPIYCkTuS0Kw8D/0MvZeBqjw1FpA8YhQ0OW4aLz1M/xE8gioxu3mMlzyuP2o82SKwvIbvh7zCYxY7pUVPvFsmPDx5Bf+6yEAbPMjXkjw2kk48INnmu5PS27xHRPw80+8SvVupMrzF+pI751YLPP3TDj0uHL69GpdmvHfCpzhN0JK8p+GwPHKRoTypZJq7K/kiOyAdwzzgz1S8ju6ZOwsqK72qBAk9qWkjvUtvDLySr1G8bvNUvXIqFTumIZq8gb2APGuDL73pJKW8EEMtvfgCtjspQr08Im4GvV1hTjuGOyi8z4YaO+4XBT3ulik9odMBPZUu1LwptD48cMD0vJj35zynQKO8F96dPDmyPTt1muq85zegvMUOLb2O5S+8/0wivZv2XLyy7Ik7ywgHPd2PHLsvHIM8tcjkvKlho7zDwEi8CZ1BPToQ8DyGzP68GbuSu6OnDTwO+Nm7PYyIu3+/ELzaC0c9ohM0vNPayDzJg9G82GovvJINqTw=';

    private const LOCAL_PROVIDER = 'local_live';

    public function __construct(private readonly FaceReferenceEmbeddingCache $templates)
    {
    }

    /**
     * Run $save only when no other account has this face. One registration is saved at a time,
     * so two accounts cannot take the same face at the same moment.
     *
     * @template T
     * @param array<int, mixed>|null $embeddings
     * @param Closure(): T $save
     * @return T
     */
    public function saveIfUnused(User $user, ?array $embeddings, Closure $save): mixed
    {
        return Cache::lock('face-registration', 60)->block(15, function () use ($user, $embeddings, $save) {
            $match = $this->otherOwner((int) $user->id, $embeddings ?? []);
            if ($match !== null) {
                $owner = User::find($match['user_id']);
                activity('biometric')->causedBy($user)->performedOn($user)->withProperties([
                    'registered_to' => $owner?->name,
                    'registered_to_user_id' => $match['user_id'],
                    'score' => round($match['score'], 3),
                ])->log('Refused face registration: this face is already on another account');

                throw new FaceAlreadyRegisteredException();
            }

            return $save();
        });
    }

    /**
     * @param array<int, mixed> $embeddings
     * @return array{user_id: int, score: float}|null
     */
    public function otherOwner(int $userId, array $embeddings): ?array
    {
        $new = array_map($this->prepare(...), $this->templates->sanitizeEmbeddings($embeddings) ?? []);
        $twinIds = app(FaceTwinService::class)->twinIds($userId);
        $best = null;
        foreach ($this->savedFaces($userId) as $ownerId => $saved) {
            if (in_array($ownerId, $twinIds, true)) {
                continue;
            }
            $score = $this->score($new, $saved);
            if ($score >= $this->limit() && $score > ($best['score'] ?? -1.0)) {
                $best = ['user_id' => $ownerId, 'score' => $score];
            }
        }

        return $best;
    }

    /**
     * Accounts that already share a face, without confirmed twins. Reads only.
     *
     * @return list<array{first: int, second: int, score: float}>
     */
    public function sharedFaces(): array
    {
        $faces = iterator_to_array($this->savedFaces());
        $ids = array_keys($faces);
        $shared = [];
        foreach ($ids as $i => $first) {
            $twinIds = app(FaceTwinService::class)->twinIds($first);
            foreach (array_diff(array_slice($ids, $i + 1), $twinIds) as $second) {
                $score = $this->score($faces[$first], $faces[$second]);
                if ($score >= $this->limit()) {
                    $shared[] = ['first' => $first, 'second' => $second, 'score' => $score];
                }
            }
        }

        return $shared;
    }

    /** Faces saved before templates were kept have only a photo. Turn a few of them into templates. */
    public function prepareOlderFaces(int $limit = 10): int
    {
        $prepared = 0;
        $unprepared = $this->cameraFaces()
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('face_biometric_enrollments')
                    ->whereColumn('face_biometric_enrollments.user_id', 'profile_face_photos.user_id')
                    ->whereNotNull('face_biometric_enrollments.template_ciphertext')
                    ->where('face_biometric_enrollments.template_ciphertext', '!=', '');
            })
            ->pluck('updated_at', 'user_id');

        foreach ($unprepared as $id => $savedAt) {
            $skipKey = 'face_template_skipped:' . $id . ':' . strtotime((string) $savedAt);
            if ($limit <= 0) {
                break;
            }
            if (Cache::has($skipKey) || $this->savedFace((int) $id) !== null) {
                continue;
            }
            $limit--;
            if ($this->prepareOlderFace((int) $id)) {
                $prepared++;
            } else {
                Cache::put($skipKey, true, now()->addDay());
            }
        }

        return $prepared;
    }

    /** Make sure a face saved before templates were kept has one now. */
    public function prepareFace(int $userId): void
    {
        if ($this->savedFace($userId) === null && $this->cameraFaces()->where('user_id', $userId)->exists()) {
            $this->prepareOlderFace($userId);
        }
    }

    private function prepareOlderFace(int $userId): bool
    {
        $user = User::find($userId);
        $enrollment = FaceBiometricEnrollment::find($userId);
        if (!$user || ($enrollment && $enrollment->provider !== self::LOCAL_PROVIDER)) {
            return false;
        }
        $version = $this->templates->metadata($userId, true)['version'] ?? null;
        try {
            $photo = app(ProfileFacePhotoService::class)->cameraReferences($user)[0] ?? null;
        } catch (\Throwable) {
            return false;
        }
        $read = is_string($photo) ? app(ProfileFaceEnrollmentService::class)->validate($photo) : [];
        $template = $version !== null && is_array($read['embeddings'] ?? null)
            ? $this->templates->encryptTemplate($version, $userId, $read['embeddings'])
            : null;
        // Skip a face that was replaced or removed while its old photo was being read.
        if ($template === null || $version !== ($this->templates->metadata($userId, true)['version'] ?? null)) {
            return false;
        }

        // The registration date shown to the person comes from these timestamps, so keep it.
        $savedAt = ProfileFacePhoto::whereKey($userId)->value('updated_at');
        $enrollment ??= (new FaceBiometricEnrollment())->forceFill([
            'user_id' => $userId,
            'status' => 'enrolled',
            'provider' => self::LOCAL_PROVIDER,
            'external_ref_id' => 'local_live_' . $userId,
            'reference_format' => 'sface-f32le-v1',
            'sample_count' => 1,
            'created_at' => $savedAt,
            'updated_at' => $savedAt,
        ]);
        $enrollment->timestamps = false;

        return $enrollment->forceFill(['template_ciphertext' => $template])->save();
    }

    /** @return \Generator<int, list<array{unit: list<float>, own: list<float>}>> */
    private function savedFaces(int $exceptUserId = 0): \Generator
    {
        foreach ($this->cameraFaces()->where('user_id', '!=', $exceptUserId)->pluck('user_id')->chunk(100) as $ids) {
            foreach ($this->templatesOf($ids) as $id => $ciphertext) {
                $embeddings = $this->templates->storedEmbeddings($ciphertext, (int) $id);
                if ($embeddings !== null) {
                    yield (int) $id => array_map($this->prepare(...), $embeddings);
                }
            }
        }
    }

    /** @return list<string>|null */
    private function savedFace(int $userId): ?array
    {
        return $this->templates->storedEmbeddings($this->templatesOf(collect([$userId]))->get($userId), $userId);
    }

    /** @return Collection<int, string|null> */
    private function templatesOf(Collection $ids): Collection
    {
        return FaceBiometricEnrollment::whereIn('user_id', $ids->all())->pluck('template_ciphertext', 'user_id');
    }

    /** The saved camera photo decides who has a face registered. Deleted accounts no longer hold one. */
    private function cameraFaces()
    {
        return ProfileFacePhoto::query()
            ->where('source_path', ProfileFacePhotoService::CAMERA_ENROLLMENT_SOURCE)
            ->whereIn('user_id', User::query()->select('id'))
            ->orderBy('user_id');
    }

    /** @return array{unit: list<float>, own: list<float>} */
    private function prepare(string $embedding): array
    {
        $unit = $this->unit(array_values(unpack('g*', (string) base64_decode($embedding, true))));

        return ['unit' => $unit, 'own' => $this->unit(array_map(static fn (float $a, float $b): float => $a - $b, $unit, $this->average()))];
    }

    /** The lower of the plain score and the score without what most faces share, as in sign-in. */
    private function score(array $first, array $second): float
    {
        $best = -1.0;
        foreach ($first as $a) {
            foreach ($second as $b) {
                $best = max($best, min($this->dot($a['unit'], $b['unit']), $this->dot($a['own'], $b['own']) + self::HANDICAP));
            }
        }

        return min(1.0, $best);
    }

    private function dot(array $a, array $b): float
    {
        $sum = 0.0;
        foreach ($a as $i => $value) {
            $sum += $value * $b[$i];
        }

        return $sum;
    }

    /** @return list<float> */
    private function unit(array $values): array
    {
        $length = sqrt($this->dot($values, $values)) ?: 1.0;

        return array_map(static fn (float $value): float => $value / $length, $values);
    }

    /** @return list<float> */
    private function average(): array
    {
        static $average = null;

        return $average ??= array_values(unpack('g*', (string) base64_decode(self::AVERAGE, true)));
    }

    private function limit(): float
    {
        $limit = filter_var(config('face_match.duplicate_threshold'), FILTER_VALIDATE_FLOAT);

        // Never looser than the sign-in limit, which would refuse many people who only look alike.
        return max((float) config('face_match.threshold'), $limit === false ? 1.0 : (float) $limit);
    }
}
