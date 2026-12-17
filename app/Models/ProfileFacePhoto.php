<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProfileFacePhoto extends Model
{
    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $fillable = ['user_id', 'image_ciphertext', 'mime_type', 'source_path'];

    protected $hidden = ['image_ciphertext'];

    protected static function booted(): void
    {
        $invalidate = static function (self $photo): void {
            $userId = (int) $photo->getKey();
            if ($userId > 0) {
                app(\App\Services\FaceReferenceEmbeddingCache::class)->forget($userId);
            }
        };

        static::saved($invalidate);
        static::deleted($invalidate);
    }
}
