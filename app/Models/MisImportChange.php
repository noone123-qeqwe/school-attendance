<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One live record that an import changed, with its values before and after, so it can be undone.
 *
 * @property array<array-key, mixed>|null $before
 * @property array<array-key, mixed>|null $after
 */
class MisImportChange extends Model
{
    public const CLASS_RECORD = 'class';
    public const SCHEDULE = 'schedule';
    public const STUDENT = 'student';

    protected $fillable = ['batch_id', 'subject_id', 'user_id', 'kind', 'action', 'before', 'after'];

    protected $casts = ['batch_id' => 'integer', 'subject_id' => 'integer', 'user_id' => 'integer', 'before' => 'array', 'after' => 'array'];

    /** @return BelongsTo<MisImportBatch, $this> */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(MisImportBatch::class, 'batch_id');
    }

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class)->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }
}
