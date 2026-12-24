<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Text printed by MIS that an admin linked to an account, so it is asked only once.
 *
 * @property list<int>|null $known_user_ids
 */
class MisAlias extends Model
{
    public const TEACHER = 'teacher';
    public const STUDENT = 'student';

    protected $fillable = ['type', 'alias_key', 'printed', 'user_id', 'known_user_ids', 'created_by'];

    protected $casts = ['user_id' => 'integer', 'known_user_ids' => 'array'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
