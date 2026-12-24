<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A file received from MIS, kept as it was uploaded.
 *
 * @property \Illuminate\Support\Carbon|null $retain_until
 */
class MisDocument extends Model
{
    protected $fillable = ['original_name', 'disk', 'path', 'sha256', 'format', 'size_bytes', 'uploaded_by', 'retain_until'];

    protected $casts = ['size_bytes' => 'integer', 'retain_until' => 'date'];

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** @return HasMany<MisImportBatch, $this> */
    public function batches(): HasMany
    {
        return $this->hasMany(MisImportBatch::class, 'document_id');
    }
}
